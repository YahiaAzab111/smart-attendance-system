<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceToken;
use App\Models\AcademicTerm;
use App\Models\AttendanceRecord;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\CourseOffering;
use App\Models\Department;
use App\Models\Holiday;
use App\Models\OfferingEnrollment;
use App\Models\Room;
use App\Models\ScheduleRule;
use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class Batch2FullLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected string $token;
    protected User $owner;
    protected AcademicTerm $term;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = EnsureDeviceToken::resolveToken();

        $this->owner = User::create([
            'id' => 'u-b2-1',
            'name' => 'أ.د. عادل إمام',
            'role' => 'doctor',
        ]);

        $this->term = AcademicTerm::create([
            'id' => 'term-b2',
            'year' => 2026,
            'term_name' => 'ربيع 2026',
            'start_date' => '2026-02-01',
            'end_date' => '2026-06-30',
            'is_current' => 1,
        ]);
    }

    public function test_lazy_session_generation_and_holiday_cancellation(): void
    {
        $dept = Department::create(['id' => 'd-gen', 'name' => 'حاسبات']);
        $room = Room::create(['id' => 'r-gen', 'name' => 'قاعة أ']);
        $course = Course::create(['id' => 'c-gen', 'code' => 'CS102', 'name' => 'تراكيب']);
        $offering = CourseOffering::create(['id' => 'off-gen', 'course_id' => $course->id, 'term_id' => $this->term->id]);

        // Slot on Sunday
        ScheduleRule::create([
            'id' => 'rule-sun',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sun',
            'start_time' => '10:00',
            'end_time' => '12:00',
            'academic_levels' => [1],
        ]);

        // 2026-02-08 is a Sunday
        $targetDate = '2026-02-08';

        // 1. GET /api/today?date=
        $res = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/today?date={$targetDate}");

        $res->assertStatus(200)
            ->assertJsonPath('date', $targetDate)
            ->assertJsonPath('weekday', 'sun')
            ->assertJsonCount(1, 'sessions');

        $session = ClassSession::where('date', $targetDate)->first();
        $this->assertNotNull($session);
        $this->assertEquals('scheduled', $session->status);

        // 2. Add holiday covering this date -> cancels the scheduled session
        $holidayRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/holidays', [
                'from_date' => '2026-02-07',
                'to_date' => '2026-02-09',
                'reason' => 'إجازة رسمية',
            ]);

        $holidayRes->assertStatus(201);
        $this->assertEquals('cancelled', $session->fresh()->status);
    }

    public function test_full_attendance_flow_and_rejections(): void
    {
        $dept = Department::create(['id' => 'd-att', 'name' => 'نظم']);
        $room = Room::create(['id' => 'r-att', 'name' => 'مدرج 3']);
        $course = Course::create(['id' => 'c-att', 'code' => 'IS201', 'name' => 'تحليل نظم']);
        $offering = CourseOffering::create(['id' => 'off-att', 'course_id' => $course->id, 'term_id' => $this->term->id]);

        $rule = ScheduleRule::create([
            'id' => 'rule-att',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sat',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'academic_levels' => [2],
        ]);
        $rule->departments()->attach($dept->id);

        $session = ClassSession::create([
            'id' => 'sess-flow',
            'schedule_id' => $rule->id,
            'date' => '2026-02-07',
            'status' => 'scheduled',
        ]);

        $student = Student::create([
            'id' => 'st-flow',
            'university_id' => '20241111',
            'name' => 'طارق جميل',
            'academic_level' => 2,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        OfferingEnrollment::create([
            'id' => 'en-flow',
            'offering_id' => $offering->id,
            'student_id' => $student->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);

        // Attempt scan before opening -> SESSION_NOT_OPEN
        $scanEarly = $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/scan", ['code' => '20241111']);
        $scanEarly->assertStatus(422)->assertJson(['code' => 'SESSION_NOT_OPEN']);

        // Open session
        $openRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/open", ['late_after_minutes' => 10]);
        $openRes->assertStatus(200);

        // Scan unknown student -> STUDENT_NOT_FOUND
        $scanUnknown = $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/scan", ['code' => '99999999']);
        $scanUnknown->assertStatus(422)->assertJson(['code' => 'STUDENT_NOT_FOUND']);

        // Successful scan with Hindi digits and spaces
        $scanSuccess = $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/scan", ['code' => ' ٢٠٢٤١١١١ ']);
        $scanSuccess->assertStatus(200)
            ->assertJsonPath('status', 'present')
            ->assertJsonPath('counters.present', 1);

        // Scan again -> ALREADY_SCANNED
        $scanDup = $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/scan", ['code' => '20241111']);
        $scanDup->assertStatus(422)->assertJson(['code' => 'ALREADY_SCANNED']);

        // Add 2nd student who does not scan
        $s2 = Student::create([
            'id' => 'st-absent',
            'university_id' => '20242222',
            'name' => 'علي كمال',
            'academic_level' => 2,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);
        AttendanceRecord::create([
            'id' => 'rec-pending',
            'session_id' => $session->id,
            'student_id' => $s2->id,
            'status' => 'pending',
        ]);

        // Close session
        $closeRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/close");
        $closeRes->assertStatus(200);

        // Second student should now be absent
        $this->assertEquals('absent', AttendanceRecord::find('rec-pending')->status);

        // Manual edit of record with audit
        $patchRes = $this->withHeader('X-Device-Token', $this->token)
            ->patchJson('/api/records/rec-pending', [
                'status' => 'absent',
                'excuse_note' => 'عذر طبي معتمد',
            ]);
        $patchRes->assertStatus(200);
        $this->assertDatabaseHas('logs_audit', ['action' => 'update_attendance_record']);
    }

    public function test_cards_and_batch_print(): void
    {
        $dept = Department::create(['id' => 'd-card', 'name' => 'حاسب']);
        $st = Student::create([
            'id' => 'st-c',
            'university_id' => '20243333',
            'name' => 'هبة محمود',
            'academic_level' => 3,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        $cardRes = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/students/{$st->id}/card");
        $cardRes->assertStatus(200)
            ->assertJsonPath('data.academic_level_arabic', 'الفرقة الثالثة')
            ->assertJsonPath('data.qr_content', '20243333');

        $qrRes = $this->withHeader('X-Device-Token', $this->token)
            ->get("/api/students/{$st->id}/qr.svg");
        $qrRes->assertStatus(200)
            ->assertHeader('Content-Type', 'image/svg+xml');

        $batchRes = $this->withHeader('X-Device-Token', $this->token)
            ->getJson('/api/cards/print-batch?level=3');
        $batchRes->assertStatus(200)
            ->assertJsonPath('count', 1);

        // Removed enrollment must be excluded from course batch print
        $course = Course::create(['id' => 'c-card', 'code' => 'CS777', 'name' => 'مادة الكروت']);
        $offering = CourseOffering::create(['id' => 'off-card', 'course_id' => $course->id, 'term_id' => $this->term->id]);
        OfferingEnrollment::create([
            'id' => 'en-card-rem',
            'offering_id' => $offering->id,
            'student_id' => $st->id,
            'status' => 'removed',
            'source' => 'manual',
        ]);

        $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/cards/print-batch?course_id={$course->id}")
            ->assertStatus(200)
            ->assertJsonPath('count', 0);
    }

    public function test_backup_export_and_import(): void
    {
        $exportRes = $this->withHeader('X-Device-Token', $this->token)
            ->get('/api/backup/export');
        $exportRes->assertStatus(200);

        // Upload fake non-sqlite file should fail
        $badFile = UploadedFile::fake()->createWithContent('backup.txt', 'not a sqlite db');
        $badImport = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/backup/import', ['file' => $badFile]);
        $badImport->assertStatus(422)
            ->assertJson(['code' => 'INVALID_BACKUP_FILE']);
    }

    public function test_course_attendance_report(): void
    {
        $course = Course::create(['id' => 'c-rep', 'code' => 'CS999', 'name' => 'مشروع']);
        $offering = CourseOffering::create(['id' => 'off-rep', 'course_id' => $course->id, 'term_id' => $this->term->id]);

        $st = Student::create([
            'id' => 'st-rep',
            'university_id' => '20247777',
            'name' => 'نور الهدى',
            'academic_level' => 4,
            'enrollment_status' => 'active',
        ]);
        OfferingEnrollment::create([
            'id' => 'en-rep',
            'offering_id' => $offering->id,
            'student_id' => $st->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);

        $res = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/courses/{$offering->id}/report");

        $res->assertStatus(200)
            ->assertJsonPath('summary.students_count', 1);
    }

    public function test_session_lifecycle_guards_and_cancellation_audit(): void
    {
        $room = Room::create(['id' => 'r-lc', 'name' => 'مدرج 9']);
        $course = Course::create(['id' => 'c-lc', 'code' => 'CS888', 'name' => 'مادة دورة الحياة']);
        $offering = CourseOffering::create(['id' => 'off-lc', 'course_id' => $course->id, 'term_id' => $this->term->id]);

        $rule = ScheduleRule::create([
            'id' => 'rule-lc',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sat',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'academic_levels' => [1],
        ]);

        $sess = ClassSession::create([
            'id' => 'sess-lc-1',
            'schedule_id' => $rule->id,
            'date' => '2026-02-07',
            'status' => 'scheduled',
        ]);

        // Cannot close a scheduled session
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$sess->id}/close")
            ->assertStatus(422)
            ->assertJsonPath('code', 'SESSION_NOT_OPEN');

        // Negative late_after_minutes returns 422, not 500
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$sess->id}/open", ['late_after_minutes' => -5])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        // Cancel scheduled session writes audit log
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$sess->id}/cancel", ['reason' => 'ظرف طارئ'])
            ->assertStatus(200);
        $this->assertEquals('cancelled', $sess->fresh()->status);
        $this->assertDatabaseHas('logs_audit', [
            'action' => 'cancel_session',
            'entity_id' => $sess->id,
        ]);

        // Cannot open a cancelled session
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$sess->id}/open")
            ->assertStatus(422)
            ->assertJsonPath('code', 'SESSION_CANCELLED');

        // Cannot cancel an already open session
        $sessOpen = ClassSession::create([
            'id' => 'sess-lc-2',
            'schedule_id' => $rule->id,
            'date' => '2026-02-14',
            'status' => 'open',
            'opened_at' => now(),
        ]);
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$sessOpen->id}/cancel")
            ->assertStatus(422)
            ->assertJsonPath('code', 'CANNOT_CANCEL_SESSION');

        // Invalid date query on /api/today and /api/week returns 422, not 500
        $this->withHeader('X-Device-Token', $this->token)
            ->getJson('/api/today?date=not-a-date')
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        $this->withHeader('X-Device-Token', $this->token)
            ->getJson('/api/week?start=not-a-date')
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR');
    }

    public function test_qr_scan_rejects_manually_excused_absence_and_preserves_record(): void
    {
        $dept = Department::create(['id' => 'd-exc', 'name' => 'علوم حاسب']);
        $room = Room::create(['id' => 'r-exc', 'name' => 'مدرج 4']);
        $course = Course::create(['id' => 'c-exc', 'code' => 'CS601', 'name' => 'أمن معلومات']);
        $offering = CourseOffering::create(['id' => 'off-exc', 'course_id' => $course->id, 'term_id' => $this->term->id]);

        $rule = ScheduleRule::create([
            'id' => 'rule-exc',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sun',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'academic_levels' => [4],
        ]);
        $rule->departments()->attach($dept->id);

        $excusedStudent = Student::create([
            'id' => 'st-exc-1',
            'university_id' => '20265001',
            'name' => 'سارة محمود',
            'academic_level' => 4,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);
        $normalStudent = Student::create([
            'id' => 'st-exc-2',
            'university_id' => '20265002',
            'name' => 'كريم عادل',
            'academic_level' => 4,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);
        $lateStudent = Student::create([
            'id' => 'st-exc-3',
            'university_id' => '20265003',
            'name' => 'عمر حسن',
            'academic_level' => 4,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        foreach ([$excusedStudent, $normalStudent, $lateStudent] as $st) {
            OfferingEnrollment::create([
                'id' => 'en-' . $st->id,
                'offering_id' => $offering->id,
                'student_id' => $st->id,
                'status' => 'confirmed',
                'source' => 'auto',
            ]);
        }

        $session = ClassSession::create([
            'id' => 'sess-exc',
            'schedule_id' => $rule->id,
            'date' => '2026-02-08',
            'status' => 'scheduled',
        ]);

        // Open session -> creates pending records
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/open", ['late_after_minutes' => 15])
            ->assertStatus(200);

        $excusedRecord = AttendanceRecord::where('session_id', $session->id)
            ->where('student_id', $excusedStudent->id)
            ->firstOrFail();
        $this->assertEquals('pending', $excusedRecord->status);

        // Manually mark excused student as absent with an Arabic excuse_note
        $this->withHeader('X-Device-Token', $this->token)
            ->patchJson("/api/records/{$excusedRecord->id}", [
                'status' => 'absent',
                'excuse_note' => 'عذر طبي معتمد من الكلية',
            ])
            ->assertStatus(200);

        $this->assertDatabaseHas('logs_audit', [
            'action' => 'update_attendance_record',
            'entity_id' => $excusedRecord->id,
        ]);

        // Attempt QR scan for manually excused student -> HTTP 422 ATTENDANCE_MANUALLY_EXCUSED (no HTTP 500)
        $scanExcused = $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/scan", ['code' => '20265001']);

        $scanExcused->assertStatus(422)
            ->assertJsonPath('code', 'ATTENDANCE_MANUALLY_EXCUSED');

        // Verify record remains absent, excuse_note intact, scanned_at null, method manual
        $excusedRecord->refresh();
        $this->assertEquals('absent', $excusedRecord->status);
        $this->assertEquals('عذر طبي معتمد من الكلية', $excusedRecord->excuse_note);
        $this->assertNull($excusedRecord->scanned_at);
        $this->assertEquals('manual', $excusedRecord->method);

        // Normal QR scan still marks present, and duplicate scan returns ALREADY_SCANNED
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/scan", ['code' => '20265002'])
            ->assertStatus(200)
            ->assertJsonPath('status', 'present');

        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/scan", ['code' => '20265002'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ALREADY_SCANNED');

        // Late scan still marks late
        $session->update(['opened_at' => now()->subMinutes(20)]);
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/scan", ['code' => '20265003'])
            ->assertStatus(200)
            ->assertJsonPath('status', 'late');

        // Verify excused student record is still intact after other scans
        $excusedRecord->refresh();
        $this->assertEquals('absent', $excusedRecord->status);
        $this->assertEquals('عذر طبي معتمد من الكلية', $excusedRecord->excuse_note);
        $this->assertNull($excusedRecord->scanned_at);
    }

    private function createReportFixture(string $suffix): array
    {
        $dept = Department::create(['id' => "d-rep-{$suffix}", 'name' => "قسم {$suffix}"]);
        $room = Room::create(['id' => "r-rep-{$suffix}", 'name' => "مدرج {$suffix}"]);
        $course = Course::create(['id' => "c-rep-{$suffix}", 'code' => "REP{$suffix}", 'name' => "مادة {$suffix}"]);
        $offering = CourseOffering::create(['id' => "off-rep-{$suffix}", 'course_id' => $course->id, 'term_id' => $this->term->id]);
        $rule = ScheduleRule::create([
            'id' => "rule-rep-{$suffix}",
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sat',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'academic_levels' => [4],
        ]);
        $rule->departments()->attach($dept->id);

        $s1 = Student::create([
            'id' => "st1-rep-{$suffix}",
            'university_id' => "202691{$suffix}1",
            'name' => 'طالب أول',
            'academic_level' => 4,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);
        $s2 = Student::create([
            'id' => "st2-rep-{$suffix}",
            'university_id' => "202691{$suffix}2",
            'name' => 'طالب ثاني',
            'academic_level' => 4,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        OfferingEnrollment::create([
            'id' => "en1-rep-{$suffix}",
            'offering_id' => $offering->id,
            'student_id' => $s1->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);
        OfferingEnrollment::create([
            'id' => "en2-rep-{$suffix}",
            'offering_id' => $offering->id,
            'student_id' => $s2->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);

        return [$offering, $rule, $s1, $s2];
    }

    public function test_course_report_populated_and_empty_closed_sessions(): void
    {
        [$offering, $rule, $s1, $s2] = $this->createReportFixture('ab');

        // TEST A — Normal populated closed session (s1 present, s2 absent -> 50% average, 1 below 75%)
        $populated = ClassSession::create([
            'id' => 'sess-rep-pop',
            'schedule_id' => $rule->id,
            'date' => '2026-02-07',
            'status' => 'closed',
            'opened_at' => '2026-02-07 09:00:00',
            'closed_at' => '2026-02-07 11:00:00',
        ]);
        AttendanceRecord::create([
            'id' => 'rec-rep-1',
            'session_id' => $populated->id,
            'student_id' => $s1->id,
            'status' => 'present',
            'method' => 'qr',
            'scanned_at' => '2026-02-07 09:05:00',
        ]);
        AttendanceRecord::create([
            'id' => 'rec-rep-2',
            'session_id' => $populated->id,
            'student_id' => $s2->id,
            'status' => 'absent',
        ]);

        $resA = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/courses/{$offering->id}/report");

        $resA->assertStatus(200)
            ->assertJsonStructure([
                'course' => ['code', 'name', 'term'],
                'summary' => ['total_sessions', 'students_count', 'average_attendance', 'below_75_count'],
                'data' => [['student_id', 'university_id', 'name', 'academic_level', 'specialization', 'present_count', 'late_count', 'absent_count', 'attendance_percentage']],
            ])
            ->assertJsonPath('summary.total_sessions', 1)
            ->assertJsonPath('summary.students_count', 2)
            ->assertJsonPath('summary.average_attendance', 50)
            ->assertJsonPath('summary.below_75_count', 1);

        // TEST B — Add one empty closed session (0 attendance records)
        ClassSession::create([
            'id' => 'sess-rep-empty-1',
            'schedule_id' => $rule->id,
            'date' => '2026-02-14',
            'status' => 'closed',
            'opened_at' => '2026-02-14 09:00:00',
            'closed_at' => '2026-02-14 11:00:00',
        ]);

        $resB = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/courses/{$offering->id}/report");

        $resB->assertStatus(200)
            ->assertJsonPath('summary.total_sessions', 1)
            ->assertJsonPath('summary.average_attendance', 50)
            ->assertJsonPath('summary.below_75_count', 1);

        $byIdB = collect($resB->json('data'))->keyBy('student_id');
        $this->assertEquals(100, $byIdB[$s1->id]['attendance_percentage']);
        $this->assertEquals(0, $byIdB[$s2->id]['attendance_percentage']);

        // TEST C — Add multiple additional empty closed sessions
        ClassSession::create([
            'id' => 'sess-rep-empty-2',
            'schedule_id' => $rule->id,
            'date' => '2026-02-21',
            'status' => 'closed',
            'opened_at' => '2026-02-21 09:00:00',
            'closed_at' => '2026-02-21 11:00:00',
        ]);
        ClassSession::create([
            'id' => 'sess-rep-empty-3',
            'schedule_id' => $rule->id,
            'date' => '2026-02-28',
            'status' => 'closed',
            'opened_at' => '2026-02-28 09:00:00',
            'closed_at' => '2026-02-28 11:00:00',
        ]);

        $resC = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/courses/{$offering->id}/report");

        $resC->assertStatus(200)
            ->assertJsonPath('summary.total_sessions', 1)
            ->assertJsonPath('summary.average_attendance', 50)
            ->assertJsonPath('summary.below_75_count', 1);
    }

    public function test_course_report_only_empty_closed_and_non_closed_sessions(): void
    {
        [$offering, $rule, $s1] = $this->createReportFixture('de');

        // TEST D — Only empty closed sessions -> total_sessions = 0, no division by zero
        ClassSession::create([
            'id' => 'sess-only-empty-1',
            'schedule_id' => $rule->id,
            'date' => '2026-02-07',
            'status' => 'closed',
            'opened_at' => '2026-02-07 09:00:00',
            'closed_at' => '2026-02-07 11:00:00',
        ]);
        ClassSession::create([
            'id' => 'sess-only-empty-2',
            'schedule_id' => $rule->id,
            'date' => '2026-02-14',
            'status' => 'closed',
            'opened_at' => '2026-02-14 09:00:00',
            'closed_at' => '2026-02-14 11:00:00',
        ]);

        $resD = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/courses/{$offering->id}/report");

        $resD->assertStatus(200)
            ->assertJsonPath('summary.total_sessions', 0)
            ->assertJsonPath('summary.students_count', 2)
            ->assertJsonPath('summary.average_attendance', 0)
            ->assertJsonPath('summary.below_75_count', 2);

        // TEST E — Cancelled, open, and scheduled sessions (even with records) remain excluded
        $openSess = ClassSession::create([
            'id' => 'sess-rep-open',
            'schedule_id' => $rule->id,
            'date' => '2026-02-21',
            'status' => 'open',
            'opened_at' => '2026-02-21 09:00:00',
        ]);
        AttendanceRecord::create([
            'id' => 'rec-rep-open',
            'session_id' => $openSess->id,
            'student_id' => $s1->id,
            'status' => 'present',
            'method' => 'qr',
            'scanned_at' => '2026-02-21 09:05:00',
        ]);
        ClassSession::create([
            'id' => 'sess-rep-sched',
            'schedule_id' => $rule->id,
            'date' => '2026-02-28',
            'status' => 'scheduled',
        ]);
        ClassSession::create([
            'id' => 'sess-rep-canc',
            'schedule_id' => $rule->id,
            'date' => '2026-03-07',
            'status' => 'cancelled',
        ]);

        $resE = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/courses/{$offering->id}/report");

        $resE->assertStatus(200)
            ->assertJsonPath('summary.total_sessions', 0)
            ->assertJsonPath('summary.average_attendance', 0)
            ->assertJsonPath('data.0.present_count', 0);
    }

    public function test_atomic_session_open_close_audit_and_stale_instance_guards(): void
    {
        $dept = Department::create(['id' => 'd-att3', 'name' => 'علوم حاسب']);
        $room = Room::create(['id' => 'r-att3', 'name' => 'مدرج 7']);
        $course = Course::create(['id' => 'c-att3', 'code' => 'CS701', 'name' => 'أنظمة التشغيل']);
        $offering = CourseOffering::create(['id' => 'off-att3', 'course_id' => $course->id, 'term_id' => $this->term->id]);
        $rule = ScheduleRule::create([
            'id' => 'rule-att3',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sat',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'academic_levels' => [4],
        ]);
        $rule->departments()->attach($dept->id);

        $s1 = Student::create(['id' => 'st-att3-1', 'university_id' => '20267001', 'name' => 'طالب 1', 'academic_level' => 4, 'department_id' => $dept->id, 'enrollment_status' => 'active']);
        $s2 = Student::create(['id' => 'st-att3-2', 'university_id' => '20267002', 'name' => 'طالب 2', 'academic_level' => 4, 'department_id' => $dept->id, 'enrollment_status' => 'active']);
        $s3 = Student::create(['id' => 'st-att3-3', 'university_id' => '20267003', 'name' => 'طالب 3', 'academic_level' => 4, 'department_id' => $dept->id, 'enrollment_status' => 'active']);

        foreach ([$s1, $s2, $s3] as $st) {
            OfferingEnrollment::create([
                'id' => 'en-' . $st->id,
                'offering_id' => $offering->id,
                'student_id' => $st->id,
                'status' => 'confirmed',
                'source' => 'auto',
            ]);
        }

        $session = ClassSession::create([
            'id' => 'sess-att3',
            'schedule_id' => $rule->id,
            'date' => '2026-02-07',
            'status' => 'scheduled',
        ]);

        // Keep a stale model snapshot before opening
        $staleBeforeOpen = ClassSession::findOrFail($session->id);

        // TEST A — Open scheduled session, then re-open (via HTTP + stale model)
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/open", ['late_after_minutes' => 15])
            ->assertStatus(200);

        $firstOpenedAt = $session->fresh()->opened_at->toDateTimeString();

        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/open", ['late_after_minutes' => 30])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SESSION_ALREADY_OPEN');

        // Stale model passed directly to service must still be rejected cleanly without overwriting opened_at
        try {
            app(\App\Services\AttendanceService::class)->openSession($staleBeforeOpen, 45);
            $this->fail('Expected SESSION_ALREADY_OPEN for stale model');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertEquals('SESSION_ALREADY_OPEN', $e->getErrorCode());
        }
        $this->assertEquals($firstOpenedAt, $session->fresh()->opened_at->toDateTimeString());
        $this->assertEquals(15, $session->fresh()->late_after_minutes);
        $this->assertEquals(3, AttendanceRecord::where('session_id', $session->id)->count());

        // Scan s1 present, s2 late
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/scan", ['code' => '20267001'])
            ->assertStatus(200)
            ->assertJsonPath('status', 'present');

        $session->update(['opened_at' => now()->subMinutes(25)]);
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/scan", ['code' => '20267002'])
            ->assertStatus(200)
            ->assertJsonPath('status', 'late');

        // Keep stale open snapshot before closing
        $staleBeforeClose = ClassSession::findOrFail($session->id);

        // TEST C — Close session: pending -> absent, present/late preserved, closed_at set, 1 AuditLog written
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/close")
            ->assertStatus(200);

        $closedSession = $session->fresh();
        $this->assertEquals('closed', $closedSession->status);
        $this->assertNotNull($closedSession->closed_at);
        $this->assertEquals('present', AttendanceRecord::where('session_id', $session->id)->where('student_id', $s1->id)->value('status'));
        $this->assertEquals('late', AttendanceRecord::where('session_id', $session->id)->where('student_id', $s2->id)->value('status'));
        $this->assertEquals('absent', AttendanceRecord::where('session_id', $session->id)->where('student_id', $s3->id)->value('status'));

        $this->assertDatabaseHas('logs_audit', [
            'action' => 'close_session',
            'entity_type' => 'ClassSession',
            'entity_id' => $session->id,
        ]);
        $this->assertEquals(1, \App\Models\AuditLog::where('action', 'close_session')->where('entity_id', $session->id)->count());

        // TEST D — Repeated close (HTTP + stale model) returns SESSION_ALREADY_CLOSED and adds no duplicate AuditLog
        $firstClosedAt = $closedSession->closed_at->toDateTimeString();

        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/close")
            ->assertStatus(422)
            ->assertJsonPath('code', 'SESSION_ALREADY_CLOSED');

        try {
            app(\App\Services\AttendanceService::class)->closeSession($staleBeforeClose);
            $this->fail('Expected SESSION_ALREADY_CLOSED for stale model');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertEquals('SESSION_ALREADY_CLOSED', $e->getErrorCode());
        }

        $this->assertEquals($firstClosedAt, $session->fresh()->closed_at->toDateTimeString());
        $this->assertEquals(1, \App\Models\AuditLog::where('action', 'close_session')->where('entity_id', $session->id)->count());
    }

    public function test_qr_scan_rejects_after_academic_term_switch(): void
    {
        $dept = Department::create(['id' => 'd-term-sw', 'name' => 'علوم حاسب']);
        $room = Room::create(['id' => 'r-term-sw', 'name' => 'مدرج 8']);
        $course = Course::create(['id' => 'c-term-sw', 'code' => 'CS702', 'name' => 'مترجمات']);
        $offering = CourseOffering::create(['id' => 'off-term-sw', 'course_id' => $course->id, 'term_id' => $this->term->id]);
        $rule = ScheduleRule::create([
            'id' => 'rule-term-sw',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sun',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'academic_levels' => [4],
        ]);
        $rule->departments()->attach($dept->id);

        $s1 = Student::create(['id' => 'st-ts-1', 'university_id' => '20268001', 'name' => 'طالب سويتش 1', 'academic_level' => 4, 'department_id' => $dept->id, 'enrollment_status' => 'active']);
        $s2 = Student::create(['id' => 'st-ts-2', 'university_id' => '20268002', 'name' => 'طالب سويتش 2', 'academic_level' => 4, 'department_id' => $dept->id, 'enrollment_status' => 'active']);

        foreach ([$s1, $s2] as $st) {
            OfferingEnrollment::create([
                'id' => 'en-' . $st->id,
                'offering_id' => $offering->id,
                'student_id' => $st->id,
                'status' => 'confirmed',
                'source' => 'auto',
            ]);
        }

        $session = ClassSession::create([
            'id' => 'sess-ts',
            'schedule_id' => $rule->id,
            'date' => '2026-02-08',
            'status' => 'scheduled',
        ]);

        // Open session while term is current and verify valid QR scan works
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/open", ['late_after_minutes' => 15])
            ->assertStatus(200);

        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/scan", ['code' => '20268001'])
            ->assertStatus(200)
            ->assertJsonPath('status', 'present');

        // Create and activate a new current academic term
        $nextTerm = AcademicTerm::create([
            'id' => 'term-next-sw',
            'year' => 2027,
            'term_name' => 'خريف 2027',
            'start_date' => '2027-09-15',
            'end_date' => '2028-01-31',
            'is_current' => 0,
        ]);

        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/terms/{$nextTerm->id}/make-current")
            ->assertStatus(200);

        // Attempt scanning s2 into the old term's still-open session -> 422 TERM_NOT_CURRENT
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/scan", ['code' => '20268002'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'TERM_NOT_CURRENT');

        // Verify s2's attendance record and session status remain unchanged
        $rec2 = AttendanceRecord::where('session_id', $session->id)->where('student_id', $s2->id)->firstOrFail();
        $this->assertEquals('pending', $rec2->status);
        $this->assertNull($rec2->scanned_at);
        $this->assertNull($rec2->method);
        $this->assertEquals('open', $session->fresh()->status);
    }

    public function test_open_session_rejects_holiday_and_preserves_valid_session(): void
    {
        $dept = Department::create(['id' => 'd-att4-h', 'name' => 'علوم حاسب']);
        $room = Room::create(['id' => 'r-att4-h', 'name' => 'مدرج 10']);
        $course = Course::create(['id' => 'c-att4-h', 'code' => 'CS801', 'name' => 'ذكاء متقدم']);
        $offering = CourseOffering::create(['id' => 'off-att4-h', 'course_id' => $course->id, 'term_id' => $this->term->id]);

        $rule = ScheduleRule::create([
            'id' => 'rule-att4-h',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sat',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'academic_levels' => [4],
        ]);
        $rule->departments()->attach($dept->id);

        $student = Student::create([
            'id' => 'st-att4-h',
            'university_id' => '20269100',
            'name' => 'طالب إجازة',
            'academic_level' => 4,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);
        OfferingEnrollment::create([
            'id' => 'en-att4-h',
            'offering_id' => $offering->id,
            'student_id' => $student->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);

        // TEST A & C — Non-holiday valid session opens and populates pending records
        $normalSess = ClassSession::create([
            'id' => 'sess-att4-normal',
            'schedule_id' => $rule->id,
            'date' => '2026-02-07',
            'status' => 'scheduled',
        ]);
        $this->assertFalse(Holiday::isHoliday('2026-02-07'));

        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$normalSess->id}/open", ['late_after_minutes' => 10])
            ->assertStatus(200)
            ->assertJsonPath('session.status', 'open');

        $this->assertEquals(1, AttendanceRecord::where('session_id', $normalSess->id)->where('status', 'pending')->count());

        // TEST F — Re-opening still returns SESSION_ALREADY_OPEN
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$normalSess->id}/open")
            ->assertStatus(422)
            ->assertJsonPath('code', 'SESSION_ALREADY_OPEN');

        // TEST B — Scheduled session exists first, then holiday is declared covering its date
        $holidaySess = ClassSession::create([
            'id' => 'sess-att4-hol',
            'schedule_id' => $rule->id,
            'date' => '2026-02-14',
            'status' => 'scheduled',
        ]);
        $this->assertFalse(Holiday::isHoliday('2026-02-14'));

        Holiday::create([
            'id' => 'hol-att4',
            'from_date' => '2026-02-13',
            'to_date' => '2026-02-15',
            'reason' => 'إجازة رسمية',
        ]);

        $auditCountBefore = \App\Models\AuditLog::count();

        $resHoliday = $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$holidaySess->id}/open", ['late_after_minutes' => 15]);

        $resHoliday->assertStatus(422)
            ->assertJsonPath('code', 'SESSION_ON_HOLIDAY');

        $freshHol = $holidaySess->fresh();
        $this->assertEquals('scheduled', $freshHol->status);
        $this->assertNull($freshHol->opened_at);
        $this->assertNull($freshHol->closed_at);
        $this->assertNull($freshHol->late_after_minutes);
        $this->assertEquals(0, AttendanceRecord::where('session_id', $holidaySess->id)->count());
        $this->assertEquals($auditCountBefore, \App\Models\AuditLog::count());
    }

    public function test_open_session_rejects_soft_deleted_schedule_and_non_current_term_distinctly(): void
    {
        $dept = Department::create(['id' => 'd-att4-sd', 'name' => 'نظم']);
        $room = Room::create(['id' => 'r-att4-sd', 'name' => 'مدرج 11']);
        $course = Course::create(['id' => 'c-att4-sd', 'code' => 'IS802', 'name' => 'أمن شبكات']);
        $offering = CourseOffering::create(['id' => 'off-att4-sd', 'course_id' => $course->id, 'term_id' => $this->term->id]);

        $rule = ScheduleRule::create([
            'id' => 'rule-att4-sd',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sun',
            'start_time' => '10:00',
            'end_time' => '12:00',
            'academic_levels' => [3],
        ]);
        $rule->departments()->attach($dept->id);

        $student = Student::create([
            'id' => 'st-att4-sd',
            'university_id' => '20269200',
            'name' => 'طالب محذوف جدوله',
            'academic_level' => 3,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);
        OfferingEnrollment::create([
            'id' => 'en-att4-sd',
            'offering_id' => $offering->id,
            'student_id' => $student->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);

        $sessDeletedRule = ClassSession::create([
            'id' => 'sess-att4-sd',
            'schedule_id' => $rule->id,
            'date' => '2026-02-08',
            'status' => 'scheduled',
        ]);

        // TEST D — Soft-delete parent ScheduleRule -> 404 SCHEDULE_DELETED (not TERM_NOT_CURRENT)
        $rule->delete();
        $this->assertSoftDeleted('rules_schedule', ['id' => $rule->id]);

        $auditCountBefore = \App\Models\AuditLog::count();

        $resDel = $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$sessDeletedRule->id}/open");

        $resDel->assertStatus(404)
            ->assertJsonPath('code', 'SCHEDULE_DELETED');

        $freshSess = $sessDeletedRule->fresh();
        $this->assertEquals('scheduled', $freshSess->status);
        $this->assertNull($freshSess->opened_at);
        $this->assertEquals(0, AttendanceRecord::where('session_id', $sessDeletedRule->id)->count());
        $this->assertEquals($auditCountBefore, \App\Models\AuditLog::count());
        $this->assertTrue(ScheduleRule::withTrashed()->findOrFail($rule->id)->trashed());

        // TEST E — Active rule in genuinely non-current term still returns 422 TERM_NOT_CURRENT
        $oldTerm = AcademicTerm::create([
            'id' => 'term-att4-old',
            'year' => 2025,
            'term_name' => 'خريف 2025',
            'start_date' => '2025-09-01',
            'end_date' => '2026-01-31',
            'is_current' => 0,
        ]);
        $oldOffering = CourseOffering::create(['id' => 'off-att4-old', 'course_id' => $course->id, 'term_id' => $oldTerm->id]);
        $oldRule = ScheduleRule::create([
            'id' => 'rule-att4-old',
            'offering_id' => $oldOffering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'mon',
            'start_time' => '10:00',
            'end_time' => '12:00',
            'academic_levels' => [3],
        ]);
        $oldSess = ClassSession::create([
            'id' => 'sess-att4-old',
            'schedule_id' => $oldRule->id,
            'date' => '2025-10-06',
            'status' => 'scheduled',
        ]);

        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$oldSess->id}/open")
            ->assertStatus(422)
            ->assertJsonPath('code', 'TERM_NOT_CURRENT');

        // TEST G — Cancelled & closed guards still return expected errors
        $cancelledSess = ClassSession::create([
            'id' => 'sess-att4-canc',
            'schedule_id' => $oldRule->id,
            'date' => '2025-10-13',
            'status' => 'cancelled',
        ]);
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$cancelledSess->id}/open")
            ->assertStatus(422)
            ->assertJsonPath('code', 'SESSION_CANCELLED');

        $closedSess = ClassSession::create([
            'id' => 'sess-att4-closed',
            'schedule_id' => $oldRule->id,
            'date' => '2025-10-20',
            'status' => 'closed',
            'opened_at' => '2025-10-20 10:00:00',
            'closed_at' => '2025-10-20 12:00:00',
        ]);
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$closedSess->id}/open")
            ->assertStatus(422)
            ->assertJsonPath('code', 'SESSION_ALREADY_CLOSED');
    }

    public function test_atomic_session_cancellation_stale_models_and_audit_rollback(): void
    {
        $dept = Department::create(['id' => 'd-att6', 'name' => 'علوم حاسب']);
        $room = Room::create(['id' => 'r-att6', 'name' => 'مدرج 12']);
        $course = Course::create(['id' => 'c-att6', 'code' => 'CS806', 'name' => 'حوكمة الجلسات']);
        $offering = CourseOffering::create(['id' => 'off-att6', 'course_id' => $course->id, 'term_id' => $this->term->id]);
        $rule = ScheduleRule::create([
            'id' => 'rule-att6',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sat',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'academic_levels' => [4],
        ]);
        $rule->departments()->attach($dept->id);

        $student = Student::create([
            'id' => 'st-att6',
            'university_id' => '20269600',
            'name' => 'طالب إلغاء',
            'academic_level' => 4,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);
        OfferingEnrollment::create([
            'id' => 'en-att6',
            'offering_id' => $offering->id,
            'student_id' => $student->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);

        // TEST A & B & E — Normal cancellation + stale model repeat + HTTP repeat
        $sessA = ClassSession::create([
            'id' => 'sess-att6-a',
            'schedule_id' => $rule->id,
            'date' => '2026-02-07',
            'status' => 'scheduled',
        ]);
        $stale1 = ClassSession::findOrFail($sessA->id);
        $stale2 = ClassSession::findOrFail($sessA->id);

        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$stale1->id}/cancel", ['reason' => 'ظرف طارئ'])
            ->assertStatus(200)
            ->assertJsonPath('session.status', 'cancelled');

        $this->assertEquals('cancelled', $sessA->fresh()->status);
        $this->assertEquals(1, \App\Models\AuditLog::where('action', 'cancel_session')->where('entity_id', $sessA->id)->count());

        // Second attempt using second stale snapshot must fail with CANNOT_CANCEL_SESSION
        try {
            app(\App\Services\AttendanceService::class)->cancelSession($stale2, 'إلغاء مكرر');
            $this->fail('Expected CANNOT_CANCEL_SESSION for stale model');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertEquals('CANNOT_CANCEL_SESSION', $e->getErrorCode());
            $this->assertEquals(422, $e->getStatusCode());
        }

        // HTTP repeated cancellation also rejected with CANNOT_CANCEL_SESSION
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$sessA->id}/cancel")
            ->assertStatus(422)
            ->assertJsonPath('code', 'CANNOT_CANCEL_SESSION');

        $this->assertEquals(1, \App\Models\AuditLog::where('action', 'cancel_session')->where('entity_id', $sessA->id)->count());

        // TEST C — Stale cancellation after opening must not overwrite open session or touch pending records
        $sessC = ClassSession::create([
            'id' => 'sess-att6-c',
            'schedule_id' => $rule->id,
            'date' => '2026-02-14',
            'status' => 'scheduled',
        ]);
        $staleScheduled = ClassSession::findOrFail($sessC->id);

        $attSvc = app(\App\Services\AttendanceService::class);
        $opened = $attSvc->openSession($sessC, 15);
        $openedAt = $opened->opened_at->toDateTimeString();
        $this->assertEquals(1, AttendanceRecord::where('session_id', $sessC->id)->where('status', 'pending')->count());

        try {
            $attSvc->cancelSession($staleScheduled, 'إلغاء متأخر');
            $this->fail('Expected CANNOT_CANCEL_SESSION after open');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertEquals('CANNOT_CANCEL_SESSION', $e->getErrorCode());
            $this->assertEquals(422, $e->getStatusCode());
        }

        $freshC = $sessC->fresh();
        $this->assertEquals('open', $freshC->status);
        $this->assertEquals($openedAt, $freshC->opened_at->toDateTimeString());
        $this->assertEquals(1, AttendanceRecord::where('session_id', $sessC->id)->where('status', 'pending')->count());
        $this->assertEquals(0, \App\Models\AuditLog::where('action', 'cancel_session')->where('entity_id', $sessC->id)->count());

        // TEST D — Closed session cannot be cancelled
        $sessD = ClassSession::create([
            'id' => 'sess-att6-d',
            'schedule_id' => $rule->id,
            'date' => '2026-02-21',
            'status' => 'closed',
            'opened_at' => '2026-02-21 09:00:00',
            'closed_at' => '2026-02-21 11:00:00',
        ]);
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$sessD->id}/cancel")
            ->assertStatus(422)
            ->assertJsonPath('code', 'CANNOT_CANCEL_SESSION');
        $this->assertEquals('closed', $sessD->fresh()->status);
        $this->assertEquals(0, \App\Models\AuditLog::where('action', 'cancel_session')->where('entity_id', $sessD->id)->count());

        // TEST F — AuditLog failure inside DB rolls back cancellation completely
        $sessF = ClassSession::create([
            'id' => 'sess-att6-f',
            'schedule_id' => $rule->id,
            'date' => '2026-02-28',
            'status' => 'scheduled',
        ]);

        \Illuminate\Support\Facades\DB::statement("CREATE TRIGGER test_fail_audit_insert BEFORE INSERT ON logs_audit BEGIN SELECT RAISE(ABORT, 'Simulated audit failure'); END;");
        try {
            $caught = false;
            try {
                $attSvc->cancelSession($sessF, 'اختبار تراجع');
            } catch (\Throwable $e) {
                $caught = true;
                $this->assertStringContainsString('Simulated audit failure', $e->getMessage());
            }
            $this->assertTrue($caught, 'Expected AuditLog insert failure to abort transaction');
        } finally {
            \Illuminate\Support\Facades\DB::statement('DROP TRIGGER IF EXISTS test_fail_audit_insert;');
        }

        $this->assertEquals('scheduled', $sessF->fresh()->status);
        $this->assertEquals(0, \App\Models\AuditLog::where('entity_id', $sessF->id)->count());
    }
}
