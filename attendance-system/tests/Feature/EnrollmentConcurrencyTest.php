<?php

namespace Tests\Feature;

use App\Models\AcademicTerm;
use App\Models\Course;
use App\Models\CourseOffering;
use App\Models\Department;
use App\Models\OfferingEnrollment;
use App\Models\Room;
use App\Models\ScheduleRule;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EnrollmentConcurrencyTest extends TestCase
{
    public function test_concurrent_sync_student_and_sync_offering_create_single_enrollment_without_errors(): void
    {
        $tempDb = tempnam(sys_get_temp_dir(), 'enr_conc_') . '.sqlite';
        touch($tempDb);

        $origDb = config('database.connections.sqlite.database');
        config(['database.connections.sqlite.database' => $tempDb]);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);
        DB::statement('PRAGMA journal_mode=WAL;');
        DB::statement('PRAGMA busy_timeout=5000;');

        try {
            $owner = User::create(['id' => 'u-ec', 'name' => 'د. تسجيل', 'role' => 'doctor']);
            $term = AcademicTerm::create([
                'id' => 't-ec',
                'year' => 2026,
                'term_name' => 'فصل تزامن التسجيل',
                'start_date' => '2026-09-01',
                'end_date' => '2027-01-31',
                'is_current' => 1,
            ]);
            $dept = Department::create(['id' => 'd-ec', 'name' => 'علوم حاسب']);
            $room = Room::create(['id' => 'r-ec', 'name' => 'مدرج 1']);
            $course = Course::create(['id' => 'c-ec', 'code' => 'CS902', 'name' => 'هندسة نظم']);
            $offering = CourseOffering::create(['id' => 'off-ec', 'course_id' => $course->id, 'term_id' => $term->id]);
            $rule = ScheduleRule::create([
                'id' => 'rule-ec',
                'offering_id' => $offering->id,
                'type' => 'lecture',
                'instructor_id' => $owner->id,
                'room_id' => $room->id,
                'weekday' => 'sat',
                'start_time' => '09:00',
                'end_time' => '11:00',
                'academic_levels' => [4],
            ]);
            $rule->departments()->attach($dept->id);

            $student = Student::create([
                'id' => 'st-ec-1',
                'university_id' => '20269955',
                'name' => 'طالب تزامن',
                'academic_level' => 4,
                'department_id' => $dept->id,
                'enrollment_status' => 'active',
            ]);

            $workerScript = tempnam(sys_get_temp_dir(), 'enr_worker_') . '.php';
            $basePath = str_replace('\\', '/', base_path());
            $code = <<<PHP
<?php
require '{$basePath}/vendor/autoload.php';
\$app = require '{$basePath}/bootstrap/app.php';
\$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\CourseOffering;
use App\Models\Student;
use App\Services\EnrollmentSyncService;
use Illuminate\Support\Facades\DB;

DB::statement('PRAGMA busy_timeout=5000;');
\$sync = \$app->make(EnrollmentSyncService::class);
\$mode = \$argv[1];

\$nowMs = (int) (microtime(true) * 1000);
\$waitUs = (100 - (\$nowMs % 100)) * 1000;
usleep(\$waitUs);

try {
    if (\$mode === 'student') {
        \$sync->syncStudent(Student::findOrFail('{$student->id}'));
    } else {
        \$sync->syncOffering(CourseOffering::findOrFail('{$offering->id}'));
    }
    echo json_encode(['ok' => true, 'mode' => \$mode]);
} catch (Throwable \$e) {
    echo json_encode(['ok' => false, 'mode' => \$mode, 'error' => get_class(\$e) . ': ' . \$e->getMessage()]);
}
PHP;
            file_put_contents($workerScript, $code);

            $env = array_merge($_ENV, $_SERVER, [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $tempDb,
            ]);
            $env = array_filter($env, fn($v) => is_string($v) || is_numeric($v));

            DB::disconnect('sqlite');

            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $p1 = proc_open([PHP_BINARY, $workerScript, 'student'], $descriptors, $pipes1, $basePath, $env);
            $p2 = proc_open([PHP_BINARY, $workerScript, 'offering'], $descriptors, $pipes2, $basePath, $env);

            fclose($pipes1[0]);
            fclose($pipes2[0]);

            $out1 = trim(stream_get_contents($pipes1[1]));
            $err1 = trim(stream_get_contents($pipes1[2]));
            fclose($pipes1[1]);
            fclose($pipes1[2]);
            proc_close($p1);

            $out2 = trim(stream_get_contents($pipes2[1]));
            $err2 = trim(stream_get_contents($pipes2[2]));
            fclose($pipes2[1]);
            fclose($pipes2[2]);
            proc_close($p2);

            @unlink($workerScript);

            DB::reconnect('sqlite');

            $r1 = json_decode($out1, true);
            $r2 = json_decode($out2, true);

            $this->assertTrue($r1['ok'] ?? false, "Worker 1 failed: $out1 | $err1");
            $this->assertTrue($r2['ok'] ?? false, "Worker 2 failed: $out2 | $err2");

            $this->assertEquals(1, OfferingEnrollment::withTrashed()
                ->where('student_id', $student->id)
                ->where('offering_id', $offering->id)
                ->count());

            $this->assertDatabaseHas('enrollments_offering', [
                'student_id' => $student->id,
                'offering_id' => $offering->id,
                'status' => 'confirmed',
                'source' => 'auto',
            ]);
            $this->assertEquals('ok', DB::selectOne('PRAGMA integrity_check')->integrity_check);
        } finally {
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
    }
}
