<?php

namespace Tests\Feature;

use App\Models\AcademicTerm;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\ClassSession;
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

class AttendanceConcurrencyTest extends TestCase
{
    private function setupTempWalDatabase(): array
    {
        $tempDb = tempnam(sys_get_temp_dir(), 'att_conc_') . '.sqlite';
        touch($tempDb);

        $origDb = config('database.connections.sqlite.database');
        config(['database.connections.sqlite.database' => $tempDb]);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);
        DB::statement('PRAGMA journal_mode=WAL;');
        DB::statement('PRAGMA busy_timeout=5000;');

        $owner = User::create(['id' => 'u-conc', 'name' => 'د. تزامن', 'role' => 'doctor']);
        $term = AcademicTerm::create([
            'id' => 't-conc',
            'year' => 2026,
            'term_name' => 'فصل التزامن',
            'start_date' => '2026-09-01',
            'end_date' => '2027-01-31',
            'is_current' => 1,
        ]);
        $dept = Department::create(['id' => 'd-conc', 'name' => 'علوم حاسب']);
        $room = Room::create(['id' => 'r-conc', 'name' => 'مدرج 1']);
        $course = Course::create(['id' => 'c-conc', 'code' => 'CS901', 'name' => 'نظم موزعة']);
        $offering = CourseOffering::create(['id' => 'off-conc', 'course_id' => $course->id, 'term_id' => $term->id]);
        $rule = ScheduleRule::create([
            'id' => 'rule-conc',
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

        foreach ([1, 2, 3] as $i) {
            $st = Student::create([
                'id' => "st-conc-{$i}",
                'university_id' => "2026990{$i}",
                'name' => "طالب {$i}",
                'academic_level' => 4,
                'department_id' => $dept->id,
                'enrollment_status' => 'active',
            ]);
            OfferingEnrollment::create([
                'id' => "en-conc-{$i}",
                'offering_id' => $offering->id,
                'student_id' => $st->id,
                'status' => 'confirmed',
                'source' => 'auto',
            ]);
        }

        $session = ClassSession::create([
            'id' => 'sess-conc',
            'schedule_id' => $rule->id,
            'date' => '2026-09-12',
            'status' => 'scheduled',
        ]);

        return [$tempDb, $origDb, $session->id];
    }

    private function teardownTempWalDatabase(string $tempDb, ?string $origDb): void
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

    private function runParallelWorkers(string $tempDb, array|string $operations, string $sessionId): array
    {
        $ops = is_array($operations) ? $operations : [$operations, $operations];
        $workerScript = tempnam(sys_get_temp_dir(), 'att_worker_') . '.php';
        $basePath = str_replace('\\', '/', base_path());
        $code = <<<PHP
<?php
require '{$basePath}/vendor/autoload.php';
\$app = require '{$basePath}/bootstrap/app.php';
\$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Exceptions\ApiException;
use App\Models\ClassSession;
use App\Services\AttendanceService;
use Illuminate\Support\Facades\DB;

DB::statement('PRAGMA busy_timeout=5000;');
\$service = \$app->make(AttendanceService::class);
\$session = ClassSession::findOrFail('{$sessionId}');
\$operation = \$argv[1] ?? 'open';

// Synchronize start at the next 100ms boundary
\$nowMs = (int) (microtime(true) * 1000);
\$waitUs = (100 - (\$nowMs % 100)) * 1000;
usleep(\$waitUs);

try {
    if (\$operation === 'open') {
        \$res = \$service->openSession(\$session, 15);
        echo json_encode(['ok' => true, 'op' => \$operation, 'opened_at' => \$res->opened_at?->toDateTimeString()]);
    } elseif (\$operation === 'close') {
        \$res = \$service->closeSession(\$session);
        echo json_encode(['ok' => true, 'op' => \$operation, 'closed_at' => \$res->closed_at?->toDateTimeString()]);
    } else {
        \$res = \$service->cancelSession(\$session, 'parallel cancel');
        echo json_encode(['ok' => true, 'op' => \$operation, 'status' => \$res->status]);
    }
} catch (ApiException \$e) {
    echo json_encode(['ok' => false, 'op' => \$operation, 'status' => \$e->getStatusCode(), 'code' => \$e->getErrorCode()]);
} catch (Throwable \$e) {
    echo json_encode(['ok' => false, 'op' => \$operation, 'status' => 500, 'error' => \$e->getMessage()]);
}
PHP;
        file_put_contents($workerScript, $code);

        $env = array_merge($_ENV, $_SERVER, [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $tempDb,
        ]);
        // Filter out non-string env entries
        $env = array_filter($env, fn($v) => is_string($v) || is_numeric($v));

        $phpBin = PHP_BINARY;
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $p1 = proc_open([$phpBin, $workerScript, $ops[0]], $descriptors, $pipes1, $basePath, $env);
        $p2 = proc_open([$phpBin, $workerScript, $ops[1]], $descriptors, $pipes2, $basePath, $env);

        fclose($pipes1[0]);
        fclose($pipes2[0]);

        $out1 = stream_get_contents($pipes1[1]);
        $err1 = stream_get_contents($pipes1[2]);
        fclose($pipes1[1]);
        fclose($pipes1[2]);
        proc_close($p1);

        $out2 = stream_get_contents($pipes2[1]);
        $err2 = stream_get_contents($pipes2[2]);
        fclose($pipes2[1]);
        fclose($pipes2[2]);
        proc_close($p2);

        @unlink($workerScript);

        return [
            ['out' => trim($out1), 'err' => trim($err1), 'json' => json_decode(trim($out1), true)],
            ['out' => trim($out2), 'err' => trim($err2), 'json' => json_decode(trim($out2), true)],
        ];
    }

    public function test_concurrent_session_opening_allows_only_one_winner_on_wal_sqlite(): void
    {
        [$tempDb, $origDb, $sessionId] = $this->setupTempWalDatabase();

        try {
            // Close parent write lock before spawning child processes
            DB::disconnect('sqlite');

            $results = $this->runParallelWorkers($tempDb, 'open', $sessionId);

            DB::reconnect('sqlite');

            $successes = collect($results)->filter(fn($r) => ($r['json']['ok'] ?? false) === true);
            $failures = collect($results)->filter(fn($r) => ($r['json']['ok'] ?? true) === false);

            $this->assertCount(1, $successes, 'Expected exactly 1 winner: ' . json_encode($results));
            $this->assertCount(1, $failures, 'Expected exactly 1 controlled rejection: ' . json_encode($results));
            $this->assertEquals('SESSION_ALREADY_OPEN', $failures->first()['json']['code'] ?? null, 'Failure payload: ' . json_encode($results));
            $this->assertEquals(422, $failures->first()['json']['status'] ?? null, 'Failure payload: ' . json_encode($results));

            $this->assertEquals('open', ClassSession::findOrFail($sessionId)->status);
            $this->assertEquals(3, AttendanceRecord::where('session_id', $sessionId)->where('status', 'pending')->count());
            $this->assertEquals('ok', DB::selectOne('PRAGMA integrity_check')->integrity_check);
        } finally {
            $this->teardownTempWalDatabase($tempDb, $origDb);
        }
    }

    public function test_concurrent_session_closing_allows_only_one_winner_and_one_audit_log_on_wal_sqlite(): void
    {
        [$tempDb, $origDb, $sessionId] = $this->setupTempWalDatabase();

        try {
            // Open session and mark 1 student present, leaving 2 pending
            $service = app(\App\Services\AttendanceService::class);
            $service->openSession(ClassSession::findOrFail($sessionId), 15);
            $service->scan(ClassSession::findOrFail($sessionId), '20269901');

            DB::disconnect('sqlite');

            $results = $this->runParallelWorkers($tempDb, 'close', $sessionId);

            DB::reconnect('sqlite');

            $successes = collect($results)->filter(fn($r) => ($r['json']['ok'] ?? false) === true);
            $failures = collect($results)->filter(fn($r) => ($r['json']['ok'] ?? true) === false);

            $this->assertCount(1, $successes, 'Expected exactly 1 close winner: ' . json_encode($results));
            $this->assertCount(1, $failures, 'Expected exactly 1 controlled rejection: ' . json_encode($results));
            $this->assertEquals('SESSION_ALREADY_CLOSED', $failures->first()['json']['code'] ?? null, 'Failure payload: ' . json_encode($results));
            $this->assertEquals(422, $failures->first()['json']['status'] ?? null, 'Failure payload: ' . json_encode($results));

            $this->assertEquals('closed', ClassSession::findOrFail($sessionId)->status);
            $this->assertEquals(1, AttendanceRecord::where('session_id', $sessionId)->where('status', 'present')->count());
            $this->assertEquals(2, AttendanceRecord::where('session_id', $sessionId)->where('status', 'absent')->count());
            $this->assertEquals(0, AttendanceRecord::where('session_id', $sessionId)->where('status', 'pending')->count());
            $this->assertEquals(1, AuditLog::where('action', 'close_session')->where('entity_id', $sessionId)->count());
            $this->assertEquals('ok', DB::selectOne('PRAGMA integrity_check')->integrity_check);
        } finally {
            $this->teardownTempWalDatabase($tempDb, $origDb);
        }
    }

    public function test_concurrent_session_cancellation_allows_only_one_winner_and_one_audit_log_on_wal_sqlite(): void
    {
        [$tempDb, $origDb, $sessionId] = $this->setupTempWalDatabase();

        try {
            DB::disconnect('sqlite');

            $results = $this->runParallelWorkers($tempDb, ['cancel', 'cancel'], $sessionId);

            DB::reconnect('sqlite');

            $successes = collect($results)->filter(fn($r) => ($r['json']['ok'] ?? false) === true);
            $failures = collect($results)->filter(fn($r) => ($r['json']['ok'] ?? true) === false);

            $this->assertCount(1, $successes, 'Expected exactly 1 cancel winner: ' . json_encode($results));
            $this->assertCount(1, $failures, 'Expected exactly 1 controlled rejection: ' . json_encode($results));
            $this->assertEquals('CANNOT_CANCEL_SESSION', $failures->first()['json']['code'] ?? null, 'Failure payload: ' . json_encode($results));
            $this->assertEquals(422, $failures->first()['json']['status'] ?? null, 'Failure payload: ' . json_encode($results));

            $this->assertEquals('cancelled', ClassSession::findOrFail($sessionId)->status);
            $this->assertEquals(0, AttendanceRecord::where('session_id', $sessionId)->count());
            $this->assertEquals(1, AuditLog::where('action', 'cancel_session')->where('entity_id', $sessionId)->count());
            $this->assertEquals('ok', DB::selectOne('PRAGMA integrity_check')->integrity_check);
        } finally {
            $this->teardownTempWalDatabase($tempDb, $origDb);
        }
    }

    public function test_concurrent_cancel_versus_open_allows_only_one_transition_on_wal_sqlite(): void
    {
        [$tempDb, $origDb, $sessionId] = $this->setupTempWalDatabase();

        try {
            DB::disconnect('sqlite');

            $results = $this->runParallelWorkers($tempDb, ['cancel', 'open'], $sessionId);

            DB::reconnect('sqlite');

            $successes = collect($results)->filter(fn($r) => ($r['json']['ok'] ?? false) === true);
            $failures = collect($results)->filter(fn($r) => ($r['json']['ok'] ?? true) === false);

            $this->assertCount(1, $successes, 'Expected exactly 1 winner between cancel and open: ' . json_encode($results));
            $this->assertCount(1, $failures, 'Expected exactly 1 controlled rejection: ' . json_encode($results));

            $winner = $successes->first()['json'];
            $loser = $failures->first()['json'];
            $this->assertEquals(422, $loser['status'] ?? null, 'Loser payload: ' . json_encode($results));

            $finalSession = ClassSession::findOrFail($sessionId);
            if ($winner['op'] === 'cancel') {
                $this->assertEquals('SESSION_CANCELLED', $loser['code'] ?? null);
                $this->assertEquals('cancelled', $finalSession->status);
                $this->assertEquals(0, AttendanceRecord::where('session_id', $sessionId)->count());
                $this->assertEquals(1, AuditLog::where('action', 'cancel_session')->where('entity_id', $sessionId)->count());
            } else {
                $this->assertEquals('CANNOT_CANCEL_SESSION', $loser['code'] ?? null);
                $this->assertEquals('open', $finalSession->status);
                $this->assertEquals(3, AttendanceRecord::where('session_id', $sessionId)->where('status', 'pending')->count());
                $this->assertEquals(0, AuditLog::where('action', 'cancel_session')->where('entity_id', $sessionId)->count());
            }

            $this->assertEquals('ok', DB::selectOne('PRAGMA integrity_check')->integrity_check);
        } finally {
            $this->teardownTempWalDatabase($tempDb, $origDb);
        }
    }
}
