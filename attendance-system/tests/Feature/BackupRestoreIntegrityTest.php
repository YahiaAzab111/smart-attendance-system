<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceToken;
use App\Models\Department;
use App\Models\Student;
use App\Models\User;
use App\Services\BackupService;
use App\Support\ArabicHelper;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

class BackupRestoreIntegrityTest extends TestCase
{
    /** @var array<int, string> */
    private array $tempFiles = [];

    /** @var array<int, string> */
    private array $preExistingBackups = [];

    private ?string $origDb = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preExistingBackups = glob(storage_path('app/backups/pre_restore_*.sqlite')) ?: [];
    }

    protected function tearDown(): void
    {
        app(BackupService::class)->setFaultInjectionHook(null);

        if ($this->origDb !== null) {
            DB::disconnect('sqlite');
            DB::purge('sqlite');
            if (function_exists('gc_collect_cycles')) {
                gc_collect_cycles();
            }
            config(['database.connections.sqlite.database' => $this->origDb]);
            DB::purge('sqlite');
            RefreshDatabaseState::$migrated = false;
            $this->origDb = null;
        }

        foreach ($this->tempFiles as $file) {
            @unlink($file);
            @unlink($file . '-wal');
            @unlink($file . '-shm');
        }

        $currentBackups = glob(storage_path('app/backups/pre_restore_*.sqlite')) ?: [];
        foreach (array_diff($currentBackups, $this->preExistingBackups) as $testSafetyFile) {
            @unlink($testSafetyFile);
        }

        parent::tearDown();
    }

    private function createIsolatedWalDatabase(string $prefix = 'att11_'): string
    {
        $dbPath = tempnam(sys_get_temp_dir(), $prefix) . '.sqlite';
        touch($dbPath);
        $this->tempFiles[] = $dbPath;

        if ($this->origDb === null) {
            $this->origDb = config('database.connections.sqlite.database');
        }

        config(['database.connections.sqlite.database' => $dbPath]);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);
        DB::statement('PRAGMA journal_mode = WAL;');
        DB::statement('PRAGMA foreign_keys = ON;');

        return $dbPath;
    }

    private function makeTempSnapshotFile(string $bytes, string $prefix = 'att11_snap_'): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix) . '.sqlite';
        file_put_contents($path, $bytes);
        $this->tempFiles[] = $path;
        return $path;
    }

    private function makeUploadedFile(string $path, string $name = 'backup.sqlite'): UploadedFile
    {
        return new UploadedFile($path, $name, 'application/x-sqlite3', null, true);
    }

    /**
     * Spawn an external PHP child process holding a live PDO + optional PDOStatement + optional uncommitted/WAL state
     * against $dbPath until we signal it to exit by creating $releaseFlagPath.
     *
     * @return array{proc: resource, pipes: array<int, resource>, ready: array<string, mixed>, lock_script: string, release_flag: string}
     */
    private function startExternalLockProcess(string $dbPath, bool $holdStatement = true): array
    {
        $lockScript = tempnam(sys_get_temp_dir(), 'att11_lock_') . '.php';
        @unlink(substr($lockScript, 0, -4));
        $releaseFlag = tempnam(sys_get_temp_dir(), 'att11_rel_') . '.flag';
        @unlink($releaseFlag);
        @unlink(substr($releaseFlag, 0, -5));
        $this->tempFiles[] = $lockScript;
        $this->tempFiles[] = $releaseFlag;

        $holdStmtLiteral = $holdStatement ? 'true' : 'false';
        $code = <<<PHP
<?php
\$db = {$this->exportPhpString($dbPath)};
\$releaseFlag = {$this->exportPhpString($releaseFlag)};
\$holdStmt = {$holdStmtLiteral};

\$pdo = new PDO('sqlite:' . \$db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
\$pdo->exec('PRAGMA journal_mode = WAL;');
\$pdo->exec('PRAGMA busy_timeout = 5000;');

\$stmt = null;
if (\$holdStmt) {
    \$pdo->beginTransaction();
    \$stmt = \$pdo->prepare('SELECT id, name FROM students ORDER BY name');
    \$stmt->execute();
    \$first = \$stmt->fetch(PDO::FETCH_ASSOC);
    // Keep both transaction/WAL lock AND open PDOStatement alive
}

fwrite(STDOUT, json_encode(['locked' => true, 'pid' => getmypid()]) . "\\n");
fflush(STDOUT);

while (!file_exists(\$releaseFlag)) {
    usleep(50000);
}

\$stmt = null;
if (\$pdo->inTransaction()) {
    \$pdo->rollBack();
}
\$pdo = null;
PHP;
        file_put_contents($lockScript, $code);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open([PHP_BINARY, $lockScript], $descriptors, $pipes, base_path());
        $this->assertIsResource($proc);
        fclose($pipes[0]);

        $readyLine = fgets($pipes[1]);
        $ready = json_decode((string) $readyLine, true);
        if (($ready['locked'] ?? false) !== true) {
            stream_set_blocking($pipes[2], false);
            $stderr = stream_get_contents($pipes[2]);
            proc_terminate($proc);
            $this->fail("External lock worker failed to report ready. stdout=" . var_export($readyLine, true) . " stderr={$stderr}");
        }

        return [
            'proc' => $proc,
            'pipes' => $pipes,
            'ready' => $ready,
            'lock_script' => $lockScript,
            'release_flag' => $releaseFlag,
        ];
    }

    private function stopExternalLockProcess(array $handle): void
    {
        touch($handle['release_flag']);
        fclose($handle['pipes'][1]);
        fclose($handle['pipes'][2]);
        proc_close($handle['proc']);
    }

    private function exportPhpString(string $val): string
    {
        return var_export($val, true);
    }

    public function test_a_normal_restore_with_marker_integrity_and_fk_verification(): void
    {
        $token = EnsureDeviceToken::resolveToken();
        $dbPath = $this->createIsolatedWalDatabase('att11_a_');

        User::create(['id' => 'u-a', 'name' => 'د. أصل', 'role' => 'doctor']);
        $dept = Department::create(['id' => 'd-a', 'name' => 'علوم حاسب']);
        Student::create([
            'id' => 'st-a-orig',
            'university_id' => '20261111',
            'name' => 'ORIGINAL',
            'academic_level' => 1,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        $exportRes = $this->withHeader('X-Device-Token', $token)->get('/api/backup/export');
        $exportRes->assertStatus(200);
        $backupPath = $this->makeTempSnapshotFile($exportRes->streamedContent(), 'att11_a_bk_');

        // Mutate DB after snapshot
        Student::where('id', 'st-a-orig')->update(['name' => 'MODIFIED']);
        Student::create([
            'id' => 'st-a-extra',
            'university_id' => '20262222',
            'name' => 'MODIFIED_EXTRA',
            'academic_level' => 2,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);
        $this->assertSame('MODIFIED', Student::find('st-a-orig')->name);
        $this->assertSame(2, Student::count());

        // Restore backup
        $importRes = $this->withHeader('X-Device-Token', $token)
            ->postJson('/api/backup/import', ['file' => $this->makeUploadedFile($backupPath)]);
        $importRes->assertStatus(200);

        $this->assertSame(1, Student::count());
        $this->assertSame('ORIGINAL', Student::findOrFail('st-a-orig')->name);
        $this->assertNull(Student::find('st-a-extra'));

        $quick = DB::select('PRAGMA quick_check');
        $this->assertSame('ok', $quick[0]->quick_check);
        $this->assertCount(0, DB::select('PRAGMA foreign_key_check'));
        $this->assertSame(realpath($dbPath), realpath((string) DB::connection('sqlite')->getDatabaseName()));

        $safetyPath = app(BackupService::class)->getLastSafetyBackupPath();
        $this->assertNotNull($safetyPath);
        $this->assertFileExists($safetyPath);
    }

    public function test_b_open_external_pdo_handle_prevents_silent_200_and_preserves_active_db(): void
    {
        $token = EnsureDeviceToken::resolveToken();
        $dbPath = $this->createIsolatedWalDatabase('att11_b_');

        User::create(['id' => 'u-b', 'name' => 'د. ب', 'role' => 'doctor']);
        $dept = Department::create(['id' => 'd-b', 'name' => 'علوم حاسب']);
        Student::create([
            'id' => 'st-b-1',
            'university_id' => '20263333',
            'name' => 'TARGET_BACKUP',
            'academic_level' => 1,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        $targetBytes = $this->withHeader('X-Device-Token', $token)->get('/api/backup/export')->streamedContent();
        $targetBackup = $this->makeTempSnapshotFile($targetBytes, 'att11_b_bk_');

        Student::where('id', 'st-b-1')->update(['name' => 'ACTIVE_BEFORE_LOCK']);

        // Release PHP-side SQLite handle first so external child owns an OS handle
        DB::disconnect('sqlite');
        DB::purge('sqlite');
        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }
        $lock = $this->startExternalLockProcess($dbPath, false);

        try {
            $importRes = $this->withHeader('X-Device-Token', $token)
                ->postJson('/api/backup/import', ['file' => $this->makeUploadedFile($targetBackup)]);

            $importRes->assertStatus(409)
                ->assertJsonPath('code', 'BACKUP_DATABASE_LOCKED');
        } finally {
            $this->stopExternalLockProcess($lock);
        }

        // Verify original DB remained untouched
        DB::reconnect('sqlite');
        $this->assertSame('ACTIVE_BEFORE_LOCK', Student::findOrFail('st-b-1')->name);
        $this->assertSame('ok', DB::selectOne('PRAGMA quick_check')->quick_check);
    }

    public function test_c_open_external_pdostatement_handle_prevents_corrupt_restore_and_preserves_active_db(): void
    {
        $token = EnsureDeviceToken::resolveToken();
        $dbPath = $this->createIsolatedWalDatabase('att11_c_');

        User::create(['id' => 'u-c', 'name' => 'د. ج', 'role' => 'doctor']);
        $dept = Department::create(['id' => 'd-c', 'name' => 'علوم حاسب']);
        Student::create([
            'id' => 'st-c-1',
            'university_id' => '20264444',
            'name' => 'TARGET_C',
            'academic_level' => 1,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        $targetBytes = $this->withHeader('X-Device-Token', $token)->get('/api/backup/export')->streamedContent();
        $targetBackup = $this->makeTempSnapshotFile($targetBytes, 'att11_c_bk_');

        Student::where('id', 'st-c-1')->update(['name' => 'KEEP_C_STMT']);

        DB::disconnect('sqlite');
        DB::purge('sqlite');
        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }
        $lock = $this->startExternalLockProcess($dbPath, true);

        try {
            $importRes = $this->withHeader('X-Device-Token', $token)
                ->postJson('/api/backup/import', ['file' => $this->makeUploadedFile($targetBackup)]);

            $importRes->assertStatus(409)
                ->assertJsonPath('code', 'BACKUP_DATABASE_LOCKED');
        } finally {
            $this->stopExternalLockProcess($lock);
        }

        DB::reconnect('sqlite');
        $this->assertSame('KEEP_C_STMT', Student::findOrFail('st-c-1')->name);
        $this->assertSame('ok', DB::selectOne('PRAGMA quick_check')->quick_check);
        $this->assertCount(0, DB::select('PRAGMA foreign_key_check'));
    }

    public function test_d_wal_sidecars_are_checkpointed_cleaned_and_restored_cleanly_after_reopen(): void
    {
        $token = EnsureDeviceToken::resolveToken();
        $dbPath = $this->createIsolatedWalDatabase('att11_d_');

        User::create(['id' => 'u-d', 'name' => 'د. د', 'role' => 'doctor']);
        $dept = Department::create(['id' => 'd-d', 'name' => 'نظم']);
        Student::create([
            'id' => 'st-d-1',
            'university_id' => '20265555',
            'name' => 'ORIGINAL_WAL',
            'academic_level' => 2,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        $snapshotBytes = $this->withHeader('X-Device-Token', $token)->get('/api/backup/export')->streamedContent();
        $snapshotPath = $this->makeTempSnapshotFile($snapshotBytes, 'att11_d_bk_');

        // Mutate in WAL mode without manual checkpoint
        Student::where('id', 'st-d-1')->update(['name' => 'MODIFIED_WAL']);
        Student::create([
            'id' => 'st-d-2',
            'university_id' => '20265556',
            'name' => 'EXTRA_WAL',
            'academic_level' => 2,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);
        $this->assertFileExists($dbPath . '-wal');

        $this->withHeader('X-Device-Token', $token)
            ->postJson('/api/backup/import', ['file' => $this->makeUploadedFile($snapshotPath)])
            ->assertStatus(200);

        // Close and reopen completely to confirm no stale WAL frames can replay
        DB::disconnect('sqlite');
        DB::purge('sqlite');
        $rawPdo = new PDO("sqlite:{$dbPath}", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $names = $rawPdo->query('SELECT name FROM students')->fetchAll(PDO::FETCH_COLUMN);
        $rawPdo = null;

        $this->assertSame(['ORIGINAL_WAL'], $names);
    }

    public function test_e_invalid_corrupt_missing_schema_fk_broken_and_incompatible_migration_backups_are_rejected(): void
    {
        $token = EnsureDeviceToken::resolveToken();
        $this->createIsolatedWalDatabase('att11_e_');

        User::create(['id' => 'u-e', 'name' => 'د. ه', 'role' => 'doctor']);
        $dept = Department::create(['id' => 'd-e', 'name' => 'علوم حاسب']);
        Student::create([
            'id' => 'st-e-1',
            'university_id' => '20266666',
            'name' => 'UNTOUCHED_E',
            'academic_level' => 3,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        $validBytes = $this->withHeader('X-Device-Token', $token)->get('/api/backup/export')->streamedContent();

        // 1. Non-SQLite file
        $nonSqlite = UploadedFile::fake()->createWithContent('bad.txt', 'plain text');
        $this->withHeader('X-Device-Token', $token)
            ->postJson('/api/backup/import', ['file' => $nonSqlite])
            ->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_BACKUP_FILE');

        // 2. Corrupted SQLite file
        $corruptPath = $this->makeTempSnapshotFile(substr($validBytes, 0, 200) . str_repeat("\xFF", 200), 'att11_cor_');
        $this->withHeader('X-Device-Token', $token)
            ->postJson('/api/backup/import', ['file' => $this->makeUploadedFile($corruptPath)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'CORRUPT_BACKUP_FILE');

        // 3. Valid SQLite missing required application tables
        $missingSchemaPath = $this->makeTempSnapshotFile('', 'att11_miss_');
        @unlink($missingSchemaPath);
        $pdo = new PDO("sqlite:{$missingSchemaPath}");
        $pdo->exec('CREATE TABLE users (id TEXT); CREATE TABLE students (id TEXT);');
        $pdo = null;
        $this->withHeader('X-Device-Token', $token)
            ->postJson('/api/backup/import', ['file' => $this->makeUploadedFile($missingSchemaPath)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'CORRUPT_BACKUP_FILE');

        // 4. Valid schema with incompatible / future migration state
        $badMigPath = $this->makeTempSnapshotFile($validBytes, 'att11_mig_');
        $pdo = new PDO("sqlite:{$badMigPath}", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("INSERT INTO migrations (migration, batch) VALUES ('2099_99_99_999999_future_incompatible', 99)");
        $pdo = null;
        $this->withHeader('X-Device-Token', $token)
            ->postJson('/api/backup/import', ['file' => $this->makeUploadedFile($badMigPath)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'INCOMPATIBLE_BACKUP_SCHEMA');

        // 5. Valid schema with broken foreign key
        $badFkPath = $this->makeTempSnapshotFile($validBytes, 'att11_fk_');
        $pdo = new PDO("sqlite:{$badFkPath}", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA foreign_keys = OFF;');
        $pdo->exec("UPDATE students SET department_id = 'non-existent-dept' WHERE id = 'st-e-1'");
        $pdo = null;
        $this->withHeader('X-Device-Token', $token)
            ->postJson('/api/backup/import', ['file' => $this->makeUploadedFile($badFkPath)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'CORRUPT_BACKUP_FILE');

        // Existing active database remained untouched
        $this->assertSame('UNTOUCHED_E', Student::findOrFail('st-e-1')->name);
    }

    public function test_f_replacement_failure_rolls_back_to_original_and_keeps_safety_backup(): void
    {
        $token = EnsureDeviceToken::resolveToken();
        $dbPath = $this->createIsolatedWalDatabase('att11_f_');

        User::create(['id' => 'u-f', 'name' => 'د. و', 'role' => 'doctor']);
        $dept = Department::create(['id' => 'd-f', 'name' => 'علوم حاسب']);
        Student::create([
            'id' => 'st-f-1',
            'university_id' => '20267777',
            'name' => 'RESTORE_TARGET_F',
            'academic_level' => 4,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        $backupBytes = $this->withHeader('X-Device-Token', $token)->get('/api/backup/export')->streamedContent();
        $backupPath = $this->makeTempSnapshotFile($backupBytes, 'att11_f_bk_');

        Student::where('id', 'st-f-1')->update(['name' => 'ORIGINAL_BEFORE_FAIL_F']);

        $backupService = app(BackupService::class);
        $backupService->setFaultInjectionHook(function (string $stage): void {
            if ($stage === 'before_activate') {
                throw new \RuntimeException('Simulated mid-swap replacement failure');
            }
        });

        $res = $this->withHeader('X-Device-Token', $token)
            ->postJson('/api/backup/import', ['file' => $this->makeUploadedFile($backupPath)]);
        $backupService->setFaultInjectionHook(null);

        $res->assertStatus(500)
            ->assertJsonPath('code', 'BACKUP_RESTORE_FAILED');

        // Active database rolled back cleanly to pre-restore state
        $this->assertSame('ORIGINAL_BEFORE_FAIL_F', Student::findOrFail('st-f-1')->name);
        $this->assertSame('ok', DB::selectOne('PRAGMA quick_check')->quick_check);
        $this->assertCount(0, DB::select('PRAGMA foreign_key_check'));

        // Verified safety backup preserved
        $safetyPath = $backupService->getLastSafetyBackupPath();
        $this->assertNotNull($safetyPath);
        $this->assertFileExists($safetyPath);

        // Also simulate post-activate failure (`after_verify`) to verify rollback after swap
        $backupService->setFaultInjectionHook(function (string $stage): void {
            if ($stage === 'after_verify') {
                throw new \RuntimeException('Simulated post-swap verification failure');
            }
        });

        $res2 = $this->withHeader('X-Device-Token', $token)
            ->postJson('/api/backup/import', ['file' => $this->makeUploadedFile($backupPath)]);
        $backupService->setFaultInjectionHook(null);

        $res2->assertStatus(500)
            ->assertJsonPath('code', 'BACKUP_RESTORE_FAILED');
        $this->assertSame('ORIGINAL_BEFORE_FAIL_F', Student::findOrFail('st-f-1')->name);
    }

    public function test_g_udfs_work_immediately_after_restore_and_reconnect(): void
    {
        $token = EnsureDeviceToken::resolveToken();
        $this->createIsolatedWalDatabase('att11_g_');

        User::create(['id' => 'u-g', 'name' => 'د. ز', 'role' => 'doctor']);
        $dept = Department::create(['id' => 'd-g', 'name' => 'علوم حاسب']);
        Student::create([
            'id' => 'st-g-1',
            'university_id' => 'CS2026G',
            'name' => 'أحمد إبراهيم مصطفى',
            'academic_level' => 1,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        $backupBytes = $this->withHeader('X-Device-Token', $token)->get('/api/backup/export')->streamedContent();
        $backupPath = $this->makeTempSnapshotFile($backupBytes, 'att11_g_bk_');

        $this->withHeader('X-Device-Token', $token)
            ->postJson('/api/backup/import', ['file' => $this->makeUploadedFile($backupPath)])
            ->assertStatus(200);

        DB::reconnect('sqlite');

        $row = DB::connection('sqlite')->selectOne(
            'SELECT norm_ar_search(?) AS ar_val, norm_univ_id(?) AS id_val',
            ['أحمد إبراهيم', '٢٠٢٦٠٥']
        );
        $this->assertSame(ArabicHelper::normalizeSearch('أحمد إبراهيم'), $row->ar_val);
        $this->assertSame(ArabicHelper::normalizeUniversityId('٢٠٢٦٠٥'), $row->id_val);
    }

    public function test_h_retry_succeeds_cleanly_after_external_lock_is_released(): void
    {
        $token = EnsureDeviceToken::resolveToken();
        $dbPath = $this->createIsolatedWalDatabase('att11_h_');

        User::create(['id' => 'u-h', 'name' => 'د. ح', 'role' => 'doctor']);
        $dept = Department::create(['id' => 'd-h', 'name' => 'علوم حاسب']);
        Student::create([
            'id' => 'st-h-1',
            'university_id' => '20268888',
            'name' => 'RESTORE_TARGET_H',
            'academic_level' => 2,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        $backupBytes = $this->withHeader('X-Device-Token', $token)->get('/api/backup/export')->streamedContent();
        $backupPath = $this->makeTempSnapshotFile($backupBytes, 'att11_h_bk_');

        Student::where('id', 'st-h-1')->update(['name' => 'LOCKED_CURRENT_H']);

        DB::disconnect('sqlite');
        DB::purge('sqlite');
        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }
        $lock = $this->startExternalLockProcess($dbPath, true);

        $lockedRes = $this->withHeader('X-Device-Token', $token)
            ->postJson('/api/backup/import', ['file' => $this->makeUploadedFile($backupPath)]);
        $lockedRes->assertStatus(409)
            ->assertJsonPath('code', 'BACKUP_DATABASE_LOCKED');

        // Release external PDOStatement + PDO handle
        $this->stopExternalLockProcess($lock);

        // Retry restore cleanly
        $retryRes = $this->withHeader('X-Device-Token', $token)
            ->postJson('/api/backup/import', ['file' => $this->makeUploadedFile($backupPath)]);
        $retryRes->assertStatus(200);

        $this->assertSame('RESTORE_TARGET_H', Student::findOrFail('st-h-1')->name);
        $this->assertSame('ok', DB::selectOne('PRAGMA quick_check')->quick_check);
        $this->assertCount(0, DB::select('PRAGMA foreign_key_check'));
    }

    public function test_i_export_captures_committed_wal_data_and_is_independently_valid(): void
    {
        $token = EnsureDeviceToken::resolveToken();
        $this->createIsolatedWalDatabase('att11_i_');

        User::create(['id' => 'u-i', 'name' => 'د. ط', 'role' => 'doctor']);
        $dept = Department::create(['id' => 'd-i', 'name' => 'علوم حاسب']);
        Student::create([
            'id' => 'st-i-wal',
            'university_id' => '20269901',
            'name' => 'طالب ملتزم في WAL',
            'academic_level' => 3,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        $res = $this->withHeader('X-Device-Token', $token)->get('/api/backup/export');
        $res->assertStatus(200)
            ->assertHeader('Content-Type', 'application/x-sqlite3');

        $exportedFile = $this->makeTempSnapshotFile($res->streamedContent(), 'att11_i_exp_');
        $pdo = new PDO("sqlite:{$exportedFile}", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $quick = $pdo->query('PRAGMA quick_check')->fetchAll(PDO::FETCH_COLUMN);
        $fk = $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);
        $studentName = $pdo->query("SELECT name FROM students WHERE id = 'st-i-wal'")->fetchColumn();
        $pdo = null;

        $this->assertSame(['ok'], $quick);
        $this->assertCount(0, $fk);
        $this->assertSame('طالب ملتزم في WAL', $studentName);
    }
}
