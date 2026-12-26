<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceToken;
use App\Models\Department;
use App\Models\Student;
use App\Models\User;
use App\Support\ArabicHelper;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

class ArtisanServeBackupRestoreTest extends TestCase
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

        $afterBackups = glob(storage_path('app/backups/pre_restore_*.sqlite')) ?: [];
        foreach (array_diff($afterBackups, $this->preExistingBackups) as $testSafetyFile) {
            @unlink($testSafetyFile);
        }

        parent::tearDown();
    }

    private function setupIsolatedFileDb(string $prefix = 'att12_'): string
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

        return $dbPath;
    }

    public function test_a_fresh_laravel_boot_does_not_open_sqlite_eagerly_and_lazy_connection_applies_pragmas_and_udfs(): void
    {
        $dbPath = $this->setupIsolatedFileDb('att12_boot_');
        $probeScript = tempnam(sys_get_temp_dir(), 'att12_probe_') . '.php';
        $this->tempFiles[] = $probeScript;

        $basePathLiteral = var_export(base_path(), true);
        $code = <<<PHP
<?php
require {$basePathLiteral} . '/vendor/autoload.php';
\$app = require {$basePathLiteral} . '/bootstrap/app.php';
\$kernel = \$app->make(Illuminate\\Contracts\\Console\\Kernel::class);
\$kernel->bootstrap();

\$connectionsAfterBoot = array_keys(Illuminate\\Support\\Facades\\DB::getConnections());

\$conn = Illuminate\\Support\\Facades\\DB::connection('sqlite');
\$fk = (int) (\$conn->selectOne('PRAGMA foreign_keys')->foreign_keys ?? -1);
\$jm = strtolower((string) (\$conn->selectOne('PRAGMA journal_mode')->journal_mode ?? ''));
\$bt = (int) (\$conn->selectOne('PRAGMA busy_timeout')->timeout ?? -1);
\$udf = \$conn->selectOne('SELECT norm_ar_search(?) AS ar, norm_univ_id(?) AS id', ['أحمد إبراهيم', '٢٠٢٦١٢']);

echo json_encode([
    'connections_after_boot' => \$connectionsAfterBoot,
    'foreign_keys' => \$fk,
    'journal_mode' => \$jm,
    'busy_timeout' => \$bt,
    'ar' => \$udf->ar,
    'id' => \$udf->id,
]);
PHP;
        file_put_contents($probeScript, $code);

        $env = array_filter(array_merge($_ENV, $_SERVER, [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $dbPath,
        ]), fn($v) => is_string($v) || is_numeric($v));

        $proc = proc_open([PHP_BINARY, $probeScript], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        $this->assertSame(0, $exit, "Bootstrap probe failed: {$stderr}");
        $payload = json_decode(trim($stdout), true);
        $this->assertIsArray($payload, "Invalid JSON from bootstrap probe: {$stdout}");

        $this->assertNotContains('sqlite', $payload['connections_after_boot'], 'SQLite should not be opened eagerly during AppServiceProvider::boot().');
        $this->assertSame(1, $payload['foreign_keys']);
        $this->assertSame('wal', $payload['journal_mode']);
        $this->assertSame(5000, $payload['busy_timeout']);
        $this->assertSame(ArabicHelper::normalizeSearch('أحمد إبراهيم'), $payload['ar']);
        $this->assertSame(ArabicHelper::normalizeUniversityId('٢٠٢٦١٢'), $payload['id']);
    }

    public function test_b_and_c_pragmas_and_udfs_persist_across_reconnect_and_purge(): void
    {
        $this->setupIsolatedFileDb('att12_pr_');

        $assertState = function (): void {
            $conn = DB::connection('sqlite');
            $this->assertSame(1, (int) ($conn->selectOne('PRAGMA foreign_keys')->foreign_keys ?? -1));
            $this->assertSame('wal', strtolower((string) ($conn->selectOne('PRAGMA journal_mode')->journal_mode ?? '')));
            $this->assertSame(5000, (int) ($conn->selectOne('PRAGMA busy_timeout')->timeout ?? -1));

            $udf = $conn->selectOne('SELECT norm_ar_search(?) AS ar, norm_univ_id(?) AS id', ['آلاء يحيى', '۲۰۲۶۹۸']);
            $this->assertSame(ArabicHelper::normalizeSearch('آلاء يحيى'), $udf->ar);
            $this->assertSame(ArabicHelper::normalizeUniversityId('۲۰۲۶۹۸'), $udf->id);
        };

        $assertState();

        DB::reconnect('sqlite');
        $assertState();

        DB::purge('sqlite');
        $assertState();
    }

    public function test_d_real_artisan_serve_restores_backup_while_running_and_preserves_external_lock_rejection(): void
    {
        $token = EnsureDeviceToken::resolveToken();
        $liveDb = database_path('database.sqlite');
        $liveShaBefore = file_exists($liveDb) ? strtoupper(hash_file('sha256', $liveDb)) : null;

        $dbPath = $this->setupIsolatedFileDb('att12_serve_');
        $exportPath = tempnam(sys_get_temp_dir(), 'att12_exp_') . '.sqlite';
        @unlink($exportPath);
        $this->tempFiles[] = $exportPath;
        $serverLog = tempnam(sys_get_temp_dir(), 'att12_srv_') . '.log';
        $this->tempFiles[] = $serverLog;

        User::create(['id' => 'u-12', 'name' => 'د. خادم', 'role' => 'doctor']);
        $dept = Department::create(['id' => 'd-12', 'name' => 'علوم حاسب']);
        Student::create([
            'id' => 'st-12-orig',
            'university_id' => '20261212',
            'name' => 'أحمد ORIGINAL_SERVE',
            'academic_level' => 1,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        // Release PHPUnit connection before handing isolated DB to artisan serve
        DB::disconnect('sqlite');
        DB::purge('sqlite');
        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }

        // Launch the exact desktop command: php artisan serve --host=127.0.0.1 --port=8014
        $env = array_filter(array_merge($_ENV, $_SERVER, [
            'APP_ENV' => 'local',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $dbPath,
        ]), fn($v) => is_string($v) || is_numeric($v));

        $srvProc = proc_open(
            [PHP_BINARY, 'artisan', 'serve', '--host=127.0.0.1', '--port=8014'],
            [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']],
            $srvPipes,
            base_path(),
            $env
        );
        $this->assertIsResource($srvProc);
        fclose($srvPipes[0]);

        $lockProc = null;
        $lockPipes = [];
        $lockScript = tempnam(sys_get_temp_dir(), 'att12_lck_') . '.php';
        @unlink($lockScript);
        $releaseFlag = tempnam(sys_get_temp_dir(), 'att12_rel_') . '.flag';
        @unlink($releaseFlag);
        $this->tempFiles[] = $lockScript;
        $this->tempFiles[] = $releaseFlag;

        $httpCall = static function (string $method, string $path, ?array $json = null) use ($token): array {
            $headers = ['Accept: application/json', 'Connection: close', "X-Device-Token: {$token}"];
            $ch = curl_init('http://127.0.0.1:8014/api' . $path);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_TIMEOUT => 30,
            ]);
            if ($json !== null) {
                $headers[] = 'Content-Type: application/json';
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE));
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return ['status' => $status, 'raw' => $raw, 'json' => is_string($raw) ? json_decode($raw, true) : null];
        };

        $uploadImport = static function (string $filePath) use ($token): array {
            $ch = curl_init('http://127.0.0.1:8014/api/backup/import');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Accept: application/json', 'Connection: close', "X-Device-Token: {$token}"],
                CURLOPT_POSTFIELDS => ['file' => new \CURLFile($filePath, 'application/x-sqlite3', basename($filePath))],
                CURLOPT_TIMEOUT => 30,
            ]);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return ['status' => $status, 'raw' => $raw, 'json' => is_string($raw) ? json_decode($raw, true) : null];
        };

        try {
            // Wait for server readiness
            $ready = false;
            for ($i = 0; $i < 50; $i++) {
                $h = $httpCall('GET', '/health');
                if ($h['status'] === 200 && ($h['json']['status'] ?? '') === 'ok') {
                    $ready = true;
                    break;
                }
                usleep(200000);
            }
            $this->assertTrue($ready, 'php artisan serve failed to respond to /api/health within 10s.');

            // Verify server is strictly reading isolated DB
            $initialStudents = $httpCall('GET', '/students');
            $this->assertSame(200, $initialStudents['status']);
            $this->assertSame(['st-12-orig'], array_column($initialStudents['json']['data'] ?? [], 'id'));

            // Export backup over HTTP
            $expRes = $httpCall('GET', '/backup/export');
            $this->assertSame(200, $expRes['status']);
            $this->assertStringStartsWith("SQLite format 3\0", (string) $expRes['raw']);
            file_put_contents($exportPath, (string) $expRes['raw']);

            $expPdo = new PDO('sqlite:' . $exportPath);
            $this->assertSame(['ok'], $expPdo->query('PRAGMA quick_check')->fetchAll(PDO::FETCH_COLUMN));
            $expPdo = null;

            // Mutate isolated DB while artisan serve parent remains alive
            $createMarker = $httpCall('POST', '/students', [
                'university_id' => '99991212',
                'name' => 'MODIFIED_SERVE_MARKER',
                'department_id' => $dept->id,
                'academic_level' => 2,
            ]);
            $this->assertSame(201, $createMarker['status']);
            $this->assertCount(1, $httpCall('GET', '/students?q=' . urlencode('MODIFIED_SERVE_MARKER'))['json']['data'] ?? []);

            // Restore while the EXACT SAME artisan serve parent process stays alive
            $restoreRes = $uploadImport($exportPath);
            $this->assertSame(200, $restoreRes['status'], 'Expected HTTP 200 under artisan serve, got: ' . $restoreRes['raw']);

            // Verify restored marker + immediate UDF functionality via the same running artisan serve
            $afterMarker = $httpCall('GET', '/students?q=' . urlencode('MODIFIED_SERVE_MARKER'));
            $this->assertSame(200, $afterMarker['status']);
            $this->assertCount(0, $afterMarker['json']['data'] ?? []);

            $udfName = $httpCall('GET', '/students?q=' . urlencode('احمد'));
            $this->assertSame(200, $udfName['status']);
            $this->assertSame(['st-12-orig'], array_column($udfName['json']['data'] ?? [], 'id'));

            $udfDigits = $httpCall('GET', '/students?q=' . urlencode('٢٠٢٦١٢١٢'));
            $this->assertSame(200, $udfDigits['status']);
            $this->assertSame(['st-12-orig'], array_column($udfDigits['json']['data'] ?? [], 'id'));

            $this->assertSame(200, $httpCall('GET', '/health')['status']);

            // Verify integrity & FK checks on isolated DB file
            $chkPdo = new PDO('sqlite:' . $dbPath);
            $this->assertSame(['ok'], $chkPdo->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN));
            $this->assertCount(0, $chkPdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC));
            $chkPdo = null;

            // Section 8: Genuine external PDO + PDOStatement lock MUST still return 409 BACKUP_DATABASE_LOCKED
            $dbEsc = addslashes($dbPath);
            $relEsc = addslashes($releaseFlag);
            $lockCode = "<?php\n\$p = new PDO('sqlite:{$dbEsc}');\n\$p->exec('PRAGMA journal_mode=WAL;');\n\$p->beginTransaction();\n\$s = \$p->prepare('SELECT id FROM students');\n\$s->execute();\n\$s->fetch();\nfwrite(STDOUT, \"LOCKED\\n\"); fflush(STDOUT);\nwhile (!file_exists('{$relEsc}')) usleep(50000);\n\$s = null; \$p->rollBack(); \$p = null;\n";
            file_put_contents($lockScript, $lockCode);

            $lockProc = proc_open([PHP_BINARY, $lockScript], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $lockPipes, base_path());
            $this->assertIsResource($lockProc);
            fclose($lockPipes[0]);
            $this->assertSame('LOCKED', trim((string) fgets($lockPipes[1])));

            $lockedRes = $uploadImport($exportPath);
            $this->assertSame(409, $lockedRes['status']);
            $this->assertSame('BACKUP_DATABASE_LOCKED', $lockedRes['json']['code'] ?? null);

            touch($releaseFlag);
            fclose($lockPipes[1]);
            fclose($lockPipes[2]);
            proc_close($lockProc);
            $lockProc = null;

            // Same artisan serve continues responding after failed locked restore
            $this->assertSame(200, $httpCall('GET', '/health')['status']);
            $this->assertCount(1, $httpCall('GET', '/students?q=' . urlencode('احمد'))['json']['data'] ?? []);

            if ($liveShaBefore !== null) {
                $this->assertSame($liveShaBefore, strtoupper(hash_file('sha256', $liveDb)));
            }
        } finally {
            if (is_resource($lockProc)) {
                touch($releaseFlag);
                foreach ($lockPipes as $p) {
                    if (is_resource($p)) @fclose($p);
                }
                @proc_close($lockProc);
            }
            $st = proc_get_status($srvProc);
            if (!empty($st['pid'])) {
                @exec('taskkill /F /T /PID ' . (int) $st['pid'] . ' >nul 2>&1');
            }
            @proc_terminate($srvProc);
            @proc_close($srvProc);
        }
    }
}
