<?php

namespace Tests\Feature;

use App\Database\SQLiteConnection;
use App\Http\Middleware\EnsureDeviceToken;
use App\Models\AcademicTerm;
use App\Models\AttendanceRecord;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\CourseOffering;
use App\Models\Department;
use App\Models\Room;
use App\Models\ScheduleRule;
use App\Models\Student;
use App\Models\User;
use App\Support\ArabicHelper;
use App\Support\SqliteUdfRegistrar;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SqliteUdfLifecycleTest extends TestCase
{
    private function setupIsolatedSqliteFile(bool $migrate = false): array
    {
        $tempDb = tempnam(sys_get_temp_dir(), 'udf_life_') . '.sqlite';
        touch($tempDb);

        $origDb = config('database.connections.sqlite.database');
        config(['database.connections.sqlite.database' => $tempDb]);
        DB::purge('sqlite');

        if ($migrate) {
            Artisan::call('migrate', ['--force' => true]);
        }

        return [$tempDb, $origDb];
    }

    private function teardownIsolatedSqliteFile(string $tempDb, ?string $origDb): void
    {
        DB::disconnect('sqlite');
        DB::purge('sqlite');
        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }
        config(['database.connections.sqlite.database' => $origDb]);
        DB::purge('sqlite');
        RefreshDatabaseState::$migrated = false;

        @unlink($tempDb);
        @unlink($tempDb . '-wal');
        @unlink($tempDb . '-shm');
    }

    public function test_a_initial_connection_registers_udfs_without_controller(): void
    {
        [$tempDb, $origDb] = $this->setupIsolatedSqliteFile();

        try {
            $connection = DB::connection('sqlite');
            $this->assertInstanceOf(SQLiteConnection::class, $connection);

            $row = $connection->selectOne(
                'SELECT norm_ar_search(?) AS ar_val, norm_univ_id(?) AS id_val',
                ['أحمد إبراهيم مصطفى', '٢٠٢٦٠١٠٢']
            );

            $this->assertSame(ArabicHelper::normalizeSearch('أحمد إبراهيم مصطفى'), $row->ar_val);
            $this->assertSame(ArabicHelper::normalizeUniversityId('٢٠٢٦٠١٠٢'), $row->id_val);
            $this->assertTrue(SqliteUdfRegistrar::isRegistered($connection->getPdo()));
        } finally {
            $this->teardownIsolatedSqliteFile($tempDb, $origDb);
        }
    }

    public function test_b_udfs_survive_db_reconnect(): void
    {
        [$tempDb, $origDb] = $this->setupIsolatedSqliteFile();

        try {
            $conn = DB::connection('sqlite');
            $firstPdo = $conn->getPdo();
            $firstPdoId = spl_object_id($firstPdo);

            // Repeated access on the same PDO stays registered on the identical instance.
            $this->assertSame($firstPdoId, spl_object_id($conn->getPdo()));
            $this->assertTrue(SqliteUdfRegistrar::isRegistered($firstPdo));

            $before = $conn->selectOne(
                'SELECT norm_ar_search(?) AS ar_val, norm_univ_id(?) AS id_val',
                ['مصطفى', 'cs-2026']
            );
            $this->assertSame(ArabicHelper::normalizeSearch('مصطفى'), $before->ar_val);
            $this->assertSame(ArabicHelper::normalizeUniversityId('cs-2026'), $before->id_val);

            DB::reconnect('sqlite');

            $reconnectedConn = DB::connection('sqlite');
            $this->assertInstanceOf(SQLiteConnection::class, $reconnectedConn);

            $after = $reconnectedConn->selectOne(
                'SELECT norm_ar_search(?) AS ar_val, norm_univ_id(?) AS id_val',
                ['إبراهيم عَلِى', '۲۰۲۶۹۹']
            );
            $this->assertSame(ArabicHelper::normalizeSearch('إبراهيم عَلِى'), $after->ar_val);
            $this->assertSame(ArabicHelper::normalizeUniversityId('۲۰۲۶۹۹'), $after->id_val);

            $secondPdo = $reconnectedConn->getPdo();
            $this->assertNotSame($firstPdoId, spl_object_id($secondPdo));
            $this->assertTrue(SqliteUdfRegistrar::isRegistered($secondPdo));
        } finally {
            $this->teardownIsolatedSqliteFile($tempDb, $origDb);
        }
    }

    public function test_c_udfs_survive_db_purge_and_new_connection(): void
    {
        [$tempDb, $origDb] = $this->setupIsolatedSqliteFile();

        try {
            $initial = DB::connection('sqlite')->selectOne(
                'SELECT norm_ar_search(?) AS ar_val',
                ['آلاء']
            );
            $this->assertSame(ArabicHelper::normalizeSearch('آلاء'), $initial->ar_val);

            DB::purge('sqlite');

            $recreated = DB::connection('sqlite');
            $this->assertInstanceOf(SQLiteConnection::class, $recreated);

            $afterPurge = $recreated->selectOne(
                'SELECT norm_ar_search(?) AS ar_val, norm_univ_id(?) AS id_val',
                ['فاطمة الزهراء', '٢٠٢٦٠٥']
            );
            $this->assertSame(ArabicHelper::normalizeSearch('فاطمة الزهراء'), $afterPurge->ar_val);
            $this->assertSame(ArabicHelper::normalizeUniversityId('٢٠٢٦٠٥'), $afterPurge->id_val);

            // Mirror BackupController::import() sequence: disconnect -> purge -> reconnect.
            DB::disconnect('sqlite');
            DB::purge('sqlite');
            DB::reconnect('sqlite');

            $afterImportFlow = DB::connection('sqlite')->selectOne(
                'SELECT norm_univ_id(?) AS id_val',
                ['CS-2026-أب']
            );
            $this->assertSame(ArabicHelper::normalizeUniversityId('CS-2026-أب'), $afterImportFlow->id_val);
        } finally {
            $this->teardownIsolatedSqliteFile($tempDb, $origDb);
        }
    }

    public function test_d_repeated_session_records_search_requests_succeed_consistently(): void
    {
        [$tempDb, $origDb] = $this->setupIsolatedSqliteFile(true);

        try {
            $token = EnsureDeviceToken::resolveToken();
            $owner = User::create(['id' => 'u-udf', 'name' => 'د. اختبار', 'role' => 'doctor']);
            $term = AcademicTerm::create([
                'id' => 't-udf',
                'year' => 2026,
                'term_name' => 'خريف 2026',
                'start_date' => '2026-09-01',
                'end_date' => '2027-01-31',
                'is_current' => 1,
            ]);
            $dept = Department::create(['id' => 'd-udf', 'name' => 'علوم حاسب']);
            $room = Room::create(['id' => 'r-udf', 'name' => 'مدرج 1']);
            $course = Course::create(['id' => 'c-udf', 'code' => 'CS700', 'name' => 'تعمية']);
            $offering = CourseOffering::create(['id' => 'off-udf', 'course_id' => $course->id, 'term_id' => $term->id]);
            $rule = ScheduleRule::create([
                'id' => 'rule-udf',
                'offering_id' => $offering->id,
                'type' => 'lecture',
                'instructor_id' => $owner->id,
                'room_id' => $room->id,
                'weekday' => 'sat',
                'start_time' => '09:00',
                'end_time' => '11:00',
                'academic_levels' => [4],
            ]);
            $session = ClassSession::create([
                'id' => 'sess-udf',
                'schedule_id' => $rule->id,
                'date' => '2026-09-05',
                'status' => 'open',
                'opened_at' => now(),
            ]);

            $s1 = Student::create([
                'id' => 'st-udf-1',
                'university_id' => '20268801',
                'name' => 'إبراهيم عَلِى مصطفى',
                'academic_level' => 4,
                'department_id' => $dept->id,
                'enrollment_status' => 'active',
            ]);
            $s2 = Student::create([
                'id' => 'st-udf-2',
                'university_id' => 'CS2026B',
                'name' => 'سارة محمود',
                'academic_level' => 4,
                'department_id' => $dept->id,
                'enrollment_status' => 'active',
            ]);

            AttendanceRecord::create(['id' => 'ar-udf-1', 'session_id' => $session->id, 'student_id' => $s1->id, 'status' => 'present']);
            AttendanceRecord::create(['id' => 'ar-udf-2', 'session_id' => $session->id, 'student_id' => $s2->id, 'status' => 'pending']);

            $headers = ['X-Device-Token' => $token];

            for ($i = 0; $i < 4; $i++) {
                if ($i === 2) {
                    DB::reconnect('sqlite');
                }

                $respAr = $this->withHeaders($headers)
                    ->getJson("/api/sessions/{$session->id}/records?search=" . urlencode('ابراهيم علي'));
                $respAr->assertOk();
                $this->assertSame(['st-udf-1'], collect($respAr->json('data'))->pluck('student_id')->all());

                $respId = $this->withHeaders($headers)
                    ->getJson("/api/sessions/{$session->id}/records?search=" . urlencode('٢٠٢٦٨٨٠١'));
                $respId->assertOk();
                $this->assertSame(['st-udf-1'], collect($respId->json('data'))->pluck('student_id')->all());
            }
        } finally {
            $this->teardownIsolatedSqliteFile($tempDb, $origDb);
        }
    }

    public function test_e_fresh_backend_bootstrap_registers_udfs_before_any_controller(): void
    {
        [$tempDb, $origDb] = $this->setupIsolatedSqliteFile();
        $probeScript = tempnam(sys_get_temp_dir(), 'udf_boot_') . '.php';

        try {
            $basePath = base_path();
            $code = <<<PHP
<?php
require '{$basePath}/vendor/autoload.php';
\$app = require '{$basePath}/bootstrap/app.php';
\$kernel = \$app->make(Illuminate\\Contracts\\Console\\Kernel::class);
\$kernel->bootstrap();

\$conn = Illuminate\\Support\\Facades\\DB::connection('sqlite');
\$row = \$conn->selectOne(
    'SELECT norm_ar_search(?) AS ar_val, norm_univ_id(?) AS id_val',
    ['أحمد مصطفى', '۲۰۲۶۱۲۳۴']
);

echo json_encode([
    'connection_class' => get_class(\$conn),
    'ar_val' => \$row->ar_val,
    'id_val' => \$row->id_val,
]);
PHP;
            file_put_contents($probeScript, $code);

            $env = array_filter(array_merge($_ENV, $_SERVER, [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $tempDb,
            ]), fn($v) => is_string($v) || is_numeric($v));

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $process = proc_open([PHP_BINARY, $probeScript], $descriptors, $pipes, $basePath, $env);
            $this->assertIsResource($process);

            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            $this->assertSame(0, $exitCode, "Child bootstrap failed: {$stderr}");
            $payload = json_decode(trim($stdout), true);
            $this->assertIsArray($payload, "Unexpected output: {$stdout}");
            $this->assertSame(SQLiteConnection::class, $payload['connection_class']);
            $this->assertSame(ArabicHelper::normalizeSearch('أحمد مصطفى'), $payload['ar_val']);
            $this->assertSame(ArabicHelper::normalizeUniversityId('۲۰۲۶۱۲۳۴'), $payload['id_val']);
        } finally {
            @unlink($probeScript);
            $this->teardownIsolatedSqliteFile($tempDb, $origDb);
        }
    }

    public function test_f_normalization_compatibility_across_arabic_and_digit_variants(): void
    {
        [$tempDb, $origDb] = $this->setupIsolatedSqliteFile();

        try {
            $conn = DB::connection('sqlite');

            $arabicCases = [
                'أحمد إبراهيم آل آمن',
                'مُحَمَّد عَلِىّ مُصْطَفَى هِجْرَة',
                'يحيى زكريا ى و ي',
                'عــبــد الــلــه',
                '',
                null,
            ];

            foreach ($arabicCases as $input) {
                $row = $conn->selectOne('SELECT norm_ar_search(?) AS val', [$input]);
                $this->assertSame(
                    ArabicHelper::normalizeSearch((string) ($input ?? '')),
                    $row->val,
                    'Mismatch in norm_ar_search for input: ' . var_export($input, true)
                );
            }

            $idCases = [
                '٢٠٢٦٠٠١٥',
                '۲۰۲۶۰۰۱۵',
                'cs-2026_0015',
                ' CS 2026 / ٢٣ ',
                'A123-b45',
                '',
                null,
            ];

            foreach ($idCases as $input) {
                $row = $conn->selectOne('SELECT norm_univ_id(?) AS val', [$input]);
                $this->assertSame(
                    ArabicHelper::normalizeUniversityId((string) ($input ?? '')),
                    $row->val,
                    'Mismatch in norm_univ_id for input: ' . var_export($input, true)
                );
            }
        } finally {
            $this->teardownIsolatedSqliteFile($tempDb, $origDb);
        }
    }

    public function test_g_non_sqlite_connections_do_not_attempt_sqlite_udf_registration(): void
    {
        $resolverCalled = false;
        $throwingResolver = static function () use (&$resolverCalled) {
            $resolverCalled = true;
            throw new \RuntimeException('PDO resolver should not be invoked for non-SQLite connections');
        };

        $mysql = new MySqlConnection($throwingResolver, 'attendance_mysql', '', ['driver' => 'mysql']);
        $pgsql = new PostgresConnection($throwingResolver, 'attendance_pgsql', '', ['driver' => 'pgsql']);

        $this->assertFalse(SqliteUdfRegistrar::supports($mysql));
        $this->assertFalse(SqliteUdfRegistrar::supports($pgsql));
        $this->assertFalse($resolverCalled);

        $this->assertNull(Connection::getResolver('mysql'));
        $this->assertNull(Connection::getResolver('pgsql'));

        $nonSqlitePdoLike = new class {
            public function query(): bool
            {
                return true;
            }
        };

        $this->assertFalse(SqliteUdfRegistrar::register($nonSqlitePdoLike));
        $this->assertFalse(SqliteUdfRegistrar::register(null));
        $this->assertFalse(SqliteUdfRegistrar::isRegistered($nonSqlitePdoLike));
    }
}
