<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Support\ArabicHelper;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDO;
use Throwable;

class BackupService
{
    private const REQUIRED_TABLES = [
        'migrations',
        'departments',
        'users',
        'students',
        'terms_academic',
        'courses',
        'offerings_course',
        'enrollments_offering',
        'rooms',
        'rules_schedule',
        'schedule_departments',
        'sessions_class',
        'records_attendance',
        'logs_audit',
        'holidays',
    ];

    private const REQUIRED_VIEWS = [
        'v_attendance_summary',
        'v_session_eligible_students',
    ];

    private const VERIFY_COUNT_TABLES = [
        'migrations',
        'departments',
        'users',
        'students',
        'terms_academic',
        'courses',
        'offerings_course',
        'enrollments_offering',
        'rooms',
        'rules_schedule',
        'sessions_class',
        'records_attendance',
    ];

    /** @var callable|null Optional fault-injection callback used only by automated tests. */
    private $faultInjectionHook = null;

    private ?string $lastSafetyBackupPath = null;

    public function setFaultInjectionHook(?callable $hook): void
    {
        $this->faultInjectionHook = $hook;
    }

    public function getLastSafetyBackupPath(): ?string
    {
        return $this->lastSafetyBackupPath;
    }

    /**
     * Create a consistent, independently verified SQLite backup file for download.
     */
    public function createExportFile(): array
    {
        $dateStr = now()->format('Y-m-d-Hi');
        $fileName = "نسخة-احتياطية-نظام-الحضور-{$dateStr}.sqlite";
        $tempPath = storage_path('app/attendance-backup-' . $dateStr . '-' . Str::uuid()->toString() . '.sqlite');

        $dbPath = config('database.connections.sqlite.database');

        if ($dbPath === ':memory:') {
            $this->exportInMemoryDatabase($tempPath);
        } else {
            if (!is_string($dbPath) || $dbPath === '' || !file_exists($dbPath)) {
                throw new ApiException('ملف قاعدة البيانات النشط غير موجود.', 'BACKUP_EXPORT_FAILED', 500);
            }

            if (DB::connection('sqlite')->transactionLevel() > 0) {
                throw new ApiException('لا يمكن تصدير نسخة احتياطية أثناء وجود معاملة قاعدة بيانات مفتوحة.', 'BACKUP_TRANSACTION_ACTIVE', 409);
            }

            $this->vacuumSnapshot($dbPath, $tempPath, 'BACKUP_EXPORT_FAILED', 'فشل إنشاء ملف النسخة الاحتياطية.');
        }

        try {
            $this->verifyDatabaseIntegrity($tempPath, 'BACKUP_EXPORT_FAILED', 'ملف النسخة الاحتياطية المصدر غير سليم.');
        } catch (Throwable $e) {
            $this->unlinkIfExists($tempPath);
            throw $e;
        }

        return [
            'path' => $tempPath,
            'filename' => $fileName,
        ];
    }

    /**
     * Validate, stage, safely swap, and verify a SQLite backup archive.
     *
     * @return array{safety_backup_path: string|null, restored_path: string}
     */
    public function restoreBackup(UploadedFile $uploaded): array
    {
        $realPath = $uploaded->getRealPath();
        if (!is_string($realPath) || $realPath === '' || !is_file($realPath) || !is_readable($realPath)) {
            throw new ApiException('تعذر قراءة ملف النسخة الاحتياطية المرفوع.', 'INVALID_BACKUP_FILE', 422);
        }

        // Step A: Validate uploaded file completely before touching the active DB
        $expectedCounts = $this->validateUploadedBackup($realPath);

        $currentDbPath = config('database.connections.sqlite.database');
        if ($currentDbPath === ':memory:') {
            $this->lastSafetyBackupPath = null;
            return [
                'safety_backup_path' => null,
                'restored_path' => ':memory:',
            ];
        }

        if (!is_string($currentDbPath) || $currentDbPath === '' || !file_exists($currentDbPath)) {
            throw new ApiException('مسار قاعدة البيانات النشط غير صالح.', 'BACKUP_RESTORE_FAILED', 500);
        }

        if (DB::connection('sqlite')->transactionLevel() > 0) {
            throw new ApiException('لا يمكن استرجاع نسخة احتياطية أثناء وجود معاملة مفتوحة.', 'BACKUP_DATABASE_LOCKED', 409);
        }

        // Step B: Create & verify safety backup before any file replacement
        $safetyBackupPath = $this->createVerifiedSafetyBackup($currentDbPath);
        $this->lastSafetyBackupPath = $safetyBackupPath;
        $originalCounts = $this->readTableCountsFromFile($safetyBackupPath);

        // Step C: Stage uploaded backup onto the same filesystem as active DB & verify it
        $dbDir = dirname($currentDbPath);
        $stagingPath = $dbDir . DIRECTORY_SEPARATOR . '.restore_stage_' . Str::uuid()->toString() . '.sqlite';
        $displacedPath = $dbDir . DIRECTORY_SEPARATOR . '.restore_prev_' . Str::uuid()->toString() . '.sqlite';

        $this->prepareVerifiedStagingFile($realPath, $stagingPath, $expectedCounts);

        // Step D: Release Laravel handles and confirm exclusive WAL checkpoint cleanly
        $this->releaseLaravelSqliteHandles();
        try {
            $this->checkpointWalExclusively($currentDbPath);
        } catch (Throwable $e) {
            $this->cleanupTempFileQuietly($stagingPath);
            $this->safeReconnectSqlite();
            throw $e;
        }

        // Step E1: Remove WAL/SHM sidecars without suppressing errors
        foreach ([$currentDbPath . '-wal', $currentDbPath . '-shm'] as $sidecar) {
            if (file_exists($sidecar)) {
                [$ok, $err] = $this->fsUnlink($sidecar);
                if (!$ok) {
                    $this->cleanupTempFileQuietly($stagingPath);
                    $this->safeReconnectSqlite();
                    throw new ApiException(
                        'تعذر إزالة ملفات WAL/SHM الجانبية لأن قاعدة البيانات ما زالت مستخدمة من عملية أخرى' . ($err ? ": {$err}" : '.'),
                        'BACKUP_DATABASE_LOCKED',
                        409
                    );
                }
            }
        }

        // Step E2: Same-volume atomic displacement (fails cleanly on Windows if any external handle holds the DB)
        [$displaced, $displaceErr] = $this->fsRename($currentDbPath, $displacedPath);
        if (!$displaced) {
            $this->cleanupTempFileQuietly($stagingPath);
            $this->safeReconnectSqlite();
            throw new ApiException(
                'تعذر استبدال قاعدة البيانات لأن ملفاً آخر ما زال يحتفظ بمقبض مفتوح عليها' . ($displaceErr ? ": {$displaceErr}" : '.'),
                'BACKUP_DATABASE_LOCKED',
                409
            );
        }

        // Step E3 & Step F: Activate staging file, reconnect, migrate if needed, verify integrity + data + UDFs
        try {
            if ($this->faultInjectionHook !== null) {
                ($this->faultInjectionHook)('before_activate', $currentDbPath, $stagingPath, $displacedPath);
            }

            [$activated, $activateErr] = $this->fsRename($stagingPath, $currentDbPath);
            if (!$activated) {
                throw new ApiException(
                    'فشل تفعيل ملف النسخة الاحتياطية المرحلي' . ($activateErr ? ": {$activateErr}" : '.'),
                    'BACKUP_RESTORE_FAILED',
                    500
                );
            }

            $this->reconnectAndVerifyRestoredDatabase($currentDbPath, $expectedCounts);

            if ($this->faultInjectionHook !== null) {
                ($this->faultInjectionHook)('after_verify', $currentDbPath, $stagingPath, $displacedPath);
            }
        } catch (Throwable $failure) {
            // Step G: Roll back to displaced original DB (or safety backup) and verify original state
            $this->rollbackAfterFailedRestore($currentDbPath, $displacedPath, $safetyBackupPath, $stagingPath, $originalCounts, $failure);
        }

        // Cleanup temporary displaced prior DB only after full verification succeeded
        if (file_exists($displacedPath)) {
            [$cleaned, $cleanErr] = $this->fsUnlink($displacedPath);
            if (!$cleaned) {
                Log::warning('Backup restore succeeded, but temporary displaced file could not be deleted.', [
                    'path' => $displacedPath,
                    'error' => $cleanErr,
                ]);
            }
        }

        return [
            'safety_backup_path' => $safetyBackupPath,
            'restored_path' => $currentDbPath,
        ];
    }

    /**
     * Validate SQLite header, PRAGMA quick_check, PRAGMA foreign_key_check, schema, and migrations.
     *
     * @return array<string, int>
     */
    private function validateUploadedBackup(string $filePath): array
    {
        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            throw new ApiException('تعذر فتح ملف النسخة الاحتياطية المرفوع.', 'INVALID_BACKUP_FILE', 422);
        }
        $header = fread($handle, 16);
        fclose($handle);

        if (!is_string($header) || !str_starts_with($header, "SQLite format 3\0")) {
            throw new ApiException('الملف المرفوع ليس قاعدة بيانات SQLite صالحة.', 'INVALID_BACKUP_FILE', 422);
        }

        $pdo = null;
        $stmt = null;
        try {
            $pdo = new PDO("sqlite:{$filePath}", null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $pdo->exec('PRAGMA busy_timeout = 3000;');
            $pdo->exec('PRAGMA foreign_keys = ON;');

            $stmt = $pdo->query('PRAGMA quick_check');
            $quick = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $stmt = null;
            if ($quick !== ['ok']) {
                throw new ApiException('ملف النسخة الاحتياطية تالف (فشل فحص التكامل).', 'CORRUPT_BACKUP_FILE', 422);
            }

            $stmt = $pdo->query('PRAGMA foreign_key_check');
            $fkViolations = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt = null;
            if (count($fkViolations) > 0) {
                throw new ApiException('ملف النسخة الاحتياطية يحتوي على انتهاكات في المفاتيح الأجنبية.', 'CORRUPT_BACKUP_FILE', 422);
            }

            $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'");
            $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $stmt = null;

            foreach (self::REQUIRED_TABLES as $table) {
                if (!in_array($table, $tables, true)) {
                    throw new ApiException("ملف النسخة الاحتياطية ناقص جداول أساسية ({$table}).", 'CORRUPT_BACKUP_FILE', 422);
                }
            }

            $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'view'");
            $views = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $stmt = null;

            foreach (self::REQUIRED_VIEWS as $view) {
                if (!in_array($view, $views, true)) {
                    throw new ApiException("ملف النسخة الاحتياطية يفتقد العروض المطلوبة ({$view}).", 'INCOMPATIBLE_BACKUP_SCHEMA', 422);
                }
            }

            $stmt = $pdo->query('SELECT migration FROM migrations');
            $backupMigrations = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $stmt = null;

            $appMigrations = $this->getApplicationMigrationNames();
            $unknown = array_diff($backupMigrations, $appMigrations);
            $missing = array_diff($appMigrations, $backupMigrations);

            if ($backupMigrations === [] || $unknown !== [] || $missing !== []) {
                throw new ApiException('حالة ترحيلات ملف النسخة الاحتياطية غير متوافقة مع هذا الإصدار.', 'INCOMPATIBLE_BACKUP_SCHEMA', 422);
            }

            return $this->readTableCountsFromPdo($pdo);
        } catch (ApiException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ApiException('فشل قراءة وفحص ملف النسخة الاحتياطية: ' . $e->getMessage(), 'CORRUPT_BACKUP_FILE', 422);
        } finally {
            $stmt = null;
            $pdo = null;
        }
    }

    /**
     * @return array<int, string>
     */
    private function getApplicationMigrationNames(): array
    {
        $files = glob(database_path('migrations/*.php')) ?: [];
        $names = array_map(static fn (string $path): string => basename($path, '.php'), $files);
        sort($names);
        return $names;
    }

    private function createVerifiedSafetyBackup(string $currentDbPath): string
    {
        $backupDir = storage_path('app/backups');
        if (!is_dir($backupDir)) {
            if (!mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
                throw new ApiException('تعذر إنشاء مجلد النسخ الاحتياطي الآمن.', 'SAFETY_BACKUP_FAILED', 500);
            }
        }

        $safetyPath = $backupDir . DIRECTORY_SEPARATOR . 'pre_restore_' . now()->format('Y-m-d_His') . '_' . Str::uuid()->toString() . '.sqlite';
        if (file_exists($safetyPath)) {
            throw new ApiException('تعارض في اسم ملف النسخة الاحتياطية الآمنة.', 'SAFETY_BACKUP_FAILED', 500);
        }

        $this->vacuumSnapshot($currentDbPath, $safetyPath, 'SAFETY_BACKUP_FAILED', 'فشل إنشاء نسخة الأمان قبل الاسترجاع.');

        try {
            $this->verifyDatabaseIntegrity($safetyPath, 'SAFETY_BACKUP_FAILED', 'فشل التحقق من سلامة نسخة الأمان قبل الاسترجاع.');
        } catch (Throwable $e) {
            $this->unlinkIfExists($safetyPath);
            throw $e;
        }

        return $safetyPath;
    }

    private function prepareVerifiedStagingFile(string $sourcePath, string $stagingPath, array $expectedCounts): void
    {
        [$copied, $copyErr] = $this->fsCopy($sourcePath, $stagingPath);
        if (!$copied) {
            throw new ApiException(
                'فشل تجهيز الملف المرحلي على نفس قرص قاعدة البيانات' . ($copyErr ? ": {$copyErr}" : '.'),
                'BACKUP_RESTORE_FAILED',
                500
            );
        }

        $pdo = null;
        $stmt = null;
        try {
            $this->verifyDatabaseIntegrity($stagingPath, 'CORRUPT_BACKUP_FILE', 'فشل التحقق من الملف المرحلي قبل التبديل.', 422);

            $pdo = new PDO("sqlite:{$stagingPath}", null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $pdo->exec('PRAGMA busy_timeout = 3000;');
            $stmt = $pdo->query('PRAGMA wal_checkpoint(TRUNCATE)');
            $stmt = null;

            $actualCounts = $this->readTableCountsFromPdo($pdo);
            if ($actualCounts !== $expectedCounts) {
                throw new ApiException('تضارب بيانات الملف المرحلي مع النسخة المرفوعة.', 'BACKUP_RESTORE_FAILED', 500);
            }
        } catch (Throwable $e) {
            $stmt = null;
            $pdo = null;
            $this->cleanupTempFileQuietly($stagingPath);
            throw $e;
        } finally {
            $stmt = null;
            $pdo = null;
        }

        foreach ([$stagingPath . '-wal', $stagingPath . '-shm'] as $sidecar) {
            if (file_exists($sidecar)) {
                [$ok, $err] = $this->fsUnlink($sidecar);
                if (!$ok) {
                    $this->cleanupTempFileQuietly($stagingPath);
                    throw new ApiException(
                        'تعذر تنظيف ملفات WAL الجانبية للملف المرحلي' . ($err ? ": {$err}" : '.'),
                        'BACKUP_RESTORE_FAILED',
                        500
                    );
                }
            }
        }
    }

    private function checkpointWalExclusively(string $currentDbPath): void
    {
        $pdo = null;
        $stmt = null;
        try {
            $pdo = new PDO("sqlite:{$currentDbPath}", null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $pdo->exec('PRAGMA busy_timeout = 500;');
            $stmt = $pdo->query('PRAGMA wal_checkpoint(TRUNCATE)');
            $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
            $stmt = null;
            $pdo = null;
            if (function_exists('gc_collect_cycles')) {
                gc_collect_cycles();
            }

            if (!is_array($row) || !array_key_exists('busy', $row)) {
                throw new ApiException('تعذر التحقق من نتيجة WAL checkpoint قبل الاسترجاع.', 'BACKUP_DATABASE_LOCKED', 409);
            }

            if ((int) $row['busy'] !== 0) {
                throw new ApiException('قاعدة البيانات مشغولة حالياً بواسطة عملية أو مقبض مفتوح ولا يمكن دمج WAL.', 'BACKUP_DATABASE_LOCKED', 409);
            }
        } catch (ApiException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ApiException('فشل تنفيذ WAL checkpoint قبل الاسترجاع: ' . $e->getMessage(), 'BACKUP_DATABASE_LOCKED', 409);
        } finally {
            $stmt = null;
            $pdo = null;
            if (function_exists('gc_collect_cycles')) {
                gc_collect_cycles();
            }
        }
    }

    private function reconnectAndVerifyRestoredDatabase(string $currentDbPath, array $expectedCounts): void
    {
        DB::reconnect('sqlite');

        $connection = DB::connection('sqlite');
        $activePath = realpath((string) $connection->getDatabaseName());
        $targetPath = realpath($currentDbPath);
        if ($activePath === false || $targetPath === false || $activePath !== $targetPath) {
            throw new ApiException('المسار النشط لقاعدة البيانات بعد إعادة الاتصال لا يطابق قاعدة البيانات المسترجعة.', 'BACKUP_RESTORE_FAILED', 500);
        }

        // Enforce WAL and foreign keys on restored connection (mirrors AppServiceProvider bootstrap)
        $connection->statement('PRAGMA foreign_keys = ON;');
        $connection->statement('PRAGMA journal_mode = WAL;');

        $exitCode = Artisan::call('migrate', ['--force' => true]);
        if ($exitCode !== 0) {
            throw new ApiException('فشل فحص أو تطبيق الترحيلات على قاعدة البيانات المسترجعة.', 'BACKUP_RESTORE_FAILED', 500);
        }

        $fkRow = $connection->selectOne('PRAGMA foreign_keys');
        if ((int) ($fkRow->foreign_keys ?? 0) !== 1) {
            throw new ApiException('تعذر تفعيل قيود المفاتيح الأجنبية على قاعدة البيانات المسترجعة.', 'BACKUP_RESTORE_FAILED', 500);
        }

        $jmRow = $connection->selectOne('PRAGMA journal_mode');
        if (strtolower((string) ($jmRow->journal_mode ?? '')) !== 'wal') {
            throw new ApiException('تعذر ضبط وضع WAL على قاعدة البيانات المسترجعة.', 'BACKUP_RESTORE_FAILED', 500);
        }

        $quickRows = $connection->select('PRAGMA quick_check');
        if (count($quickRows) !== 1 || ($quickRows[0]->quick_check ?? null) !== 'ok') {
            throw new ApiException('فشل فحص سلامة قاعدة البيانات المسترجعة بعد التبديل.', 'BACKUP_RESTORE_FAILED', 500);
        }

        $fkViolations = $connection->select('PRAGMA foreign_key_check');
        if (count($fkViolations) > 0) {
            throw new ApiException('تحتوي قاعدة البيانات المسترجعة على انتهاكات للمفاتيح الأجنبية.', 'BACKUP_RESTORE_FAILED', 500);
        }

        foreach ($expectedCounts as $table => $expectedCount) {
            $actualCount = (int) $connection->table($table)->count();
            if ($actualCount !== $expectedCount) {
                throw new ApiException("عدم تطابق بيانات الجدول ({$table}) بعد الاسترجاع.", 'BACKUP_RESTORE_FAILED', 500);
            }
        }

        $udfRow = $connection->selectOne(
            'SELECT norm_ar_search(?) AS ar_val, norm_univ_id(?) AS id_val',
            ['أحمد مصطفى', '٢٠٢٦٠٥']
        );
        if (
            ($udfRow->ar_val ?? null) !== ArabicHelper::normalizeSearch('أحمد مصطفى') ||
            ($udfRow->id_val ?? null) !== ArabicHelper::normalizeUniversityId('٢٠٢٦٠٥')
        ) {
            throw new ApiException('فشل التحقق من دوال SQLite المخصصة بعد الاسترجاع.', 'BACKUP_RESTORE_FAILED', 500);
        }
    }

    private function rollbackAfterFailedRestore(
        string $currentDbPath,
        string $displacedPath,
        string $safetyBackupPath,
        string $stagingPath,
        array $originalCounts,
        Throwable $originalFailure
    ): never {
        $this->releaseLaravelSqliteHandles();

        foreach ([$currentDbPath . '-wal', $currentDbPath . '-shm', $currentDbPath] as $target) {
            if (file_exists($target)) {
                [$removed, $removeErr] = $this->fsUnlink($target);
                if (!$removed) {
                    throw new ApiException(
                        'فشل التراجع عن الاسترجاع: تعذر إزالة الملف المعطوب. نسخة الأمان محفوظة في: ' . $safetyBackupPath . ($removeErr ? " ({$removeErr})" : ''),
                        'BACKUP_ROLLBACK_FAILED',
                        500
                    );
                }
            }
        }

        $rolledBack = false;
        $rollbackError = null;
        if (file_exists($displacedPath)) {
            [$rolledBack, $rollbackError] = $this->fsRename($displacedPath, $currentDbPath);
        }

        if (!$rolledBack) {
            [$rolledBack, $rollbackError] = $this->fsCopy($safetyBackupPath, $currentDbPath);
        }

        if (!$rolledBack) {
            throw new ApiException(
                'فشل التراجع التلقائي إلى قاعدة البيانات الأصلية. نسخة الأمان محفوظة في: ' . $safetyBackupPath . ($rollbackError ? " ({$rollbackError})" : ''),
                'BACKUP_ROLLBACK_FAILED',
                500
            );
        }

        try {
            $this->reconnectAndVerifyRestoredDatabase($currentDbPath, $originalCounts);
        } catch (Throwable $verifyErr) {
            throw new ApiException(
                'فشل التحقق من سلامة قاعدة البيانات بعد التراجع التلقائي (' . $verifyErr->getMessage() . '). نسخة الأمان محفوظة في: ' . $safetyBackupPath,
                'BACKUP_ROLLBACK_FAILED',
                500
            );
        }

        $this->cleanupTempFileQuietly($stagingPath);
        if (file_exists($displacedPath)) {
            $this->fsUnlink($displacedPath);
        }

        if ($originalFailure instanceof ApiException) {
            throw new ApiException(
                $originalFailure->getMessage() . ' تم التراجع واستعادة قاعدة البيانات الأصلية بأمان.',
                $originalFailure->getErrorCode(),
                $originalFailure->getStatusCode()
            );
        }

        throw new ApiException(
            'فشلت عملية الاسترجاع وتم التراجع واستعادة قاعدة البيانات الأصلية بأمان: ' . $originalFailure->getMessage(),
            'BACKUP_RESTORE_FAILED',
            500
        );
    }

    private function exportInMemoryDatabase(string $destPath): void
    {
        $sourcePdo = DB::connection('sqlite')->getPdo();
        $destPdo = null;
        $stmt = null;

        try {
            $destPdo = new PDO("sqlite:{$destPath}", null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $destPdo->exec('PRAGMA foreign_keys = OFF;');

            $objects = $sourcePdo->query(
                "SELECT type, name, sql FROM sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%' ORDER BY CASE type WHEN 'table' THEN 1 WHEN 'index' THEN 2 WHEN 'view' THEN 3 ELSE 4 END, name"
            )->fetchAll(PDO::FETCH_ASSOC);

            foreach ($objects as $obj) {
                $destPdo->exec($obj['sql']);
                if ($obj['type'] === 'table') {
                    $tableName = '"' . str_replace('"', '""', $obj['name']) . '"';
                    $rows = $sourcePdo->query("SELECT * FROM {$tableName}")->fetchAll(PDO::FETCH_NUM);
                    if ($rows !== []) {
                        $placeholders = implode(', ', array_fill(0, count($rows[0]), '?'));
                        $stmt = $destPdo->prepare("INSERT INTO {$tableName} VALUES ({$placeholders})");
                        foreach ($rows as $row) {
                            $stmt->execute($row);
                        }
                        $stmt = null;
                    }
                }
            }

            $destPdo->exec('PRAGMA foreign_keys = ON;');
        } catch (Throwable $e) {
            $stmt = null;
            $destPdo = null;
            $this->cleanupTempFileQuietly($destPath);
            throw new ApiException('فشل تصدير قاعدة البيانات الاختبارية: ' . $e->getMessage(), 'BACKUP_EXPORT_FAILED', 500);
        } finally {
            $stmt = null;
            $destPdo = null;
        }
    }

    private function vacuumSnapshot(string $sourcePath, string $destPath, string $errorCode, string $errorMessage): void
    {
        $pdo = null;
        try {
            $escapedDest = str_replace("'", "''", $destPath);
            $pdo = new PDO("sqlite:{$sourcePath}", null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $pdo->exec('PRAGMA busy_timeout = 5000;');
            $pdo->exec("VACUUM INTO '{$escapedDest}'");
        } catch (Throwable $e) {
            $pdo = null;
            $this->cleanupTempFileQuietly($destPath);
            throw new ApiException($errorMessage . ': ' . $e->getMessage(), $errorCode, 500);
        } finally {
            $pdo = null;
        }
    }

    private function verifyDatabaseIntegrity(string $filePath, string $errorCode, string $errorMessage, int $statusCode = 500): void
    {
        $pdo = null;
        $stmt = null;
        try {
            $pdo = new PDO("sqlite:{$filePath}", null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $pdo->exec('PRAGMA busy_timeout = 3000;');
            $pdo->exec('PRAGMA foreign_keys = ON;');

            $stmt = $pdo->query('PRAGMA quick_check');
            $quick = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $stmt = null;
            if ($quick !== ['ok']) {
                throw new ApiException($errorMessage, $errorCode, $statusCode);
            }

            $stmt = $pdo->query('PRAGMA foreign_key_check');
            $fkViolations = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt = null;
            if (count($fkViolations) > 0) {
                throw new ApiException($errorMessage, $errorCode, $statusCode);
            }
        } catch (ApiException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ApiException($errorMessage . ': ' . $e->getMessage(), $errorCode, $statusCode);
        } finally {
            $stmt = null;
            $pdo = null;
        }
    }

    /**
     * @return array<string, int>
     */
    private function readTableCountsFromFile(string $filePath): array
    {
        $pdo = null;
        try {
            $pdo = new PDO("sqlite:{$filePath}", null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            return $this->readTableCountsFromPdo($pdo);
        } finally {
            $pdo = null;
        }
    }

    /**
     * @return array<string, int>
     */
    private function readTableCountsFromPdo(PDO $pdo): array
    {
        $counts = [];
        foreach (self::VERIFY_COUNT_TABLES as $table) {
            $stmt = $pdo->query("SELECT COUNT(*) FROM \"{$table}\"");
            $counts[$table] = (int) $stmt->fetchColumn();
            $stmt = null;
        }
        return $counts;
    }

    private function releaseLaravelSqliteHandles(): void
    {
        DB::disconnect('sqlite');
        DB::purge('sqlite');
        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }
    }

    private function safeReconnectSqlite(): void
    {
        try {
            DB::reconnect('sqlite');
        } catch (Throwable $e) {
            Log::warning('Failed to reconnect SQLite after aborted restore.', ['error' => $e->getMessage()]);
        }
    }

    private function unlinkIfExists(string $path): void
    {
        if (file_exists($path)) {
            $this->fsUnlink($path);
        }
    }

    private function cleanupTempFileQuietly(string $path): void
    {
        foreach ([$path, $path . '-wal', $path . '-shm'] as $candidate) {
            if (file_exists($candidate)) {
                [$ok, $err] = $this->fsUnlink($candidate);
                if (!$ok) {
                    Log::warning('Failed to remove temporary backup artifact.', ['path' => $candidate, 'error' => $err]);
                }
            }
        }
    }

    /**
     * @return array{0: bool, 1: string|null}
     */
    private function fsUnlink(string $path): array
    {
        return $this->runCheckedFsOp(static fn (): bool => unlink($path));
    }

    /**
     * @return array{0: bool, 1: string|null}
     */
    private function fsRename(string $from, string $to): array
    {
        return $this->runCheckedFsOp(static fn (): bool => rename($from, $to));
    }

    /**
     * @return array{0: bool, 1: string|null}
     */
    private function fsCopy(string $from, string $to): array
    {
        return $this->runCheckedFsOp(static fn (): bool => copy($from, $to));
    }

    /**
     * Execute a filesystem call capturing any PHP warning cleanly without suppressing failures.
     *
     * @return array{0: bool, 1: string|null}
     */
    private function runCheckedFsOp(callable $op): array
    {
        $capturedError = null;
        set_error_handler(static function (int $severity, string $message) use (&$capturedError): bool {
            $capturedError = $message;
            return true;
        });

        try {
            $ok = (bool) $op();
        } finally {
            restore_error_handler();
        }

        return [$ok, $capturedError];
    }
}
