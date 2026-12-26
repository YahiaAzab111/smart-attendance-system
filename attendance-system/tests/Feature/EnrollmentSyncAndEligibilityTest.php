<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceToken;
use App\Models\AcademicTerm;
use App\Models\Course;
use App\Models\CourseOffering;
use App\Models\Department;
use App\Models\OfferingEnrollment;
use App\Models\Room;
use App\Models\ScheduleRule;
use App\Models\Student;
use App\Models\User;
use App\Services\EnrollmentSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EnrollmentSyncAndEligibilityTest extends TestCase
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
            'id' => 'user-1',
            'name' => 'د. حسام',
            'role' => 'doctor',
        ]);

        $this->term = AcademicTerm::create([
            'id' => 'term-curr',
            'year' => 2026,
            'term_name' => 'خريف 2026',
            'start_date' => '2026-10-01',
            'end_date' => '2027-02-01',
            'is_current' => 1,
        ]);
    }

    public function test_automatic_enrollment_matches_year_and_specialization(): void
    {
        $deptCS = Department::create(['id' => 'dept-cs', 'name' => 'حاسب']);
        $deptMath = Department::create(['id' => 'dept-math', 'name' => 'رياضيات']);

        $course = Course::create(['id' => 'c1', 'code' => 'CS301', 'name' => 'ذكاء اصطناعي']);
        $offering = CourseOffering::create(['id' => 'off-1', 'course_id' => $course->id, 'term_id' => $this->term->id]);
        $room = Room::create(['id' => 'r1', 'name' => 'مدرج 1']);

        // Slot for 3rd year CS only
        $rule = ScheduleRule::create([
            'id' => 'rule-1',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sat',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'academic_levels' => [3],
        ]);
        $rule->departments()->attach($deptCS->id);

        // Student 1: 3rd year, CS -> should be enrolled
        $s1 = Student::create([
            'id' => 's1',
            'university_id' => '20240001',
            'name' => 'طالب 1',
            'academic_level' => 3,
            'department_id' => $deptCS->id,
            'enrollment_status' => 'active',
        ]);

        // Student 2: 3rd year, Math -> should NOT match
        $s2 = Student::create([
            'id' => 's2',
            'university_id' => '20240002',
            'name' => 'طالب 2',
            'academic_level' => 3,
            'department_id' => $deptMath->id,
            'enrollment_status' => 'active',
        ]);

        // Student 3: 2nd year, CS -> should NOT match
        $s3 = Student::create([
            'id' => 's3',
            'university_id' => '20240003',
            'name' => 'طالب 3',
            'academic_level' => 2,
            'department_id' => $deptCS->id,
            'enrollment_status' => 'active',
        ]);

        $service = app(EnrollmentSyncService::class);
        $service->syncStudent($s1);
        $service->syncStudent($s2);
        $service->syncStudent($s3);

        $this->assertDatabaseHas('enrollments_offering', [
            'offering_id' => $offering->id,
            'student_id' => $s1->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);

        $this->assertDatabaseMissing('enrollments_offering', [
            'offering_id' => $offering->id,
            'student_id' => $s2->id,
        ]);

        $this->assertDatabaseMissing('enrollments_offering', [
            'offering_id' => $offering->id,
            'student_id' => $s3->id,
        ]);
    }

    public function test_removed_enrollment_is_sticky(): void
    {
        $dept = Department::create(['id' => 'dept-all', 'name' => 'عام']);
        $course = Course::create(['id' => 'c2', 'code' => 'GEN101', 'name' => 'مهارات']);
        $offering = CourseOffering::create(['id' => 'off-2', 'course_id' => $course->id, 'term_id' => $this->term->id]);
        $room = Room::create(['id' => 'r2', 'name' => 'مدرج 2']);

        $rule = ScheduleRule::create([
            'id' => 'rule-2',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sun',
            'start_time' => '10:00',
            'end_time' => '12:00',
            'academic_levels' => [1],
        ]);

        $s = Student::create([
            'id' => 's-sticky',
            'university_id' => '20249999',
            'name' => 'طالب منسحب',
            'academic_level' => 1,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        $service = app(EnrollmentSyncService::class);
        $service->syncStudent($s);

        // Mark as removed
        $enrollment = OfferingEnrollment::where('student_id', $s->id)->where('offering_id', $offering->id)->first();
        $enrollment->update(['status' => 'removed']);

        // Run sync again
        $service->syncStudent($s);

        // Still removed!
        $this->assertEquals('removed', $enrollment->fresh()->status);
    }

    public function test_v_session_eligible_students_view_with_manual_bypass(): void
    {
        $deptCS = Department::create(['id' => 'dept-cs-2', 'name' => 'حاسب']);
        $deptIS = Department::create(['id' => 'dept-is-2', 'name' => 'نظم']);

        $course = Course::create(['id' => 'c3', 'code' => 'CS401', 'name' => 'تخرج']);
        $offering = CourseOffering::create(['id' => 'off-3', 'course_id' => $course->id, 'term_id' => $this->term->id]);
        $room = Room::create(['id' => 'r3', 'name' => 'معمل 1']);

        // Rule: 4th year, CS only
        $rule = ScheduleRule::create([
            'id' => 'rule-3',
            'offering_id' => $offering->id,
            'type' => 'section',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'mon',
            'start_time' => '12:00',
            'end_time' => '14:00',
            'academic_levels' => [4],
        ]);
        $rule->departments()->attach($deptCS->id);

        $session = \App\Models\ClassSession::create([
            'id' => 'sess-1',
            'schedule_id' => $rule->id,
            'date' => '2026-10-12',
            'status' => 'scheduled',
        ]);

        // Student A: 4th year, CS, auto enrolled
        $sA = Student::create([
            'id' => 'sA',
            'university_id' => '20200001',
            'name' => 'طالب مستوفي',
            'academic_level' => 4,
            'department_id' => $deptCS->id,
            'enrollment_status' => 'active',
        ]);
        OfferingEnrollment::create([
            'id' => 'en-A',
            'offering_id' => $offering->id,
            'student_id' => $sA->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);

        // Student B: 3rd year, IS (repeater from another year/spec) -> manual enrollment
        $sB = Student::create([
            'id' => 'sB',
            'university_id' => '20210002',
            'name' => 'طالب محول/باقي للإعادة',
            'academic_level' => 3,
            'department_id' => $deptIS->id,
            'enrollment_status' => 'active',
        ]);
        OfferingEnrollment::create([
            'id' => 'en-B',
            'offering_id' => $offering->id,
            'student_id' => $sB->id,
            'status' => 'confirmed',
            'source' => 'manual',
        ]);

        // Student C: Inactive student with confirmed enrollment -> NOT eligible
        $sC = Student::create([
            'id' => 'sC',
            'university_id' => '20200003',
            'name' => 'طالب مفصول',
            'academic_level' => 4,
            'department_id' => $deptCS->id,
            'enrollment_status' => 'suspended',
        ]);
        OfferingEnrollment::create([
            'id' => 'en-C',
            'offering_id' => $offering->id,
            'student_id' => $sC->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);

        $eligibleStudentIds = DB::table('v_session_eligible_students')
            ->where('session_id', $session->id)
            ->pluck('student_id')
            ->toArray();

        $this->assertContains($sA->id, $eligibleStudentIds);
        $this->assertContains($sB->id, $eligibleStudentIds); // Manual bypasses year & spec
        $this->assertNotContains($sC->id, $eligibleStudentIds); // Suspended is excluded
    }

    private function createMatchingOffering(): array
    {
        $dept = Department::create(['id' => 'dept-att7', 'name' => 'علوم حاسب']);
        $course = Course::create(['id' => 'c-att7', 'code' => 'CS770', 'name' => 'مادة التحقق']);
        $offering = CourseOffering::create(['id' => 'off-att7', 'course_id' => $course->id, 'term_id' => $this->term->id]);
        $room = Room::create(['id' => 'r-att7', 'name' => 'مدرج 1']);

        $rule = ScheduleRule::create([
            'id' => 'rule-att7',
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

        return [$dept, $offering];
    }

    public function test_inactive_and_soft_deleted_students_cannot_receive_auto_enrollments(): void
    {
        [$dept, $offering] = $this->createMatchingOffering();
        $service = app(EnrollmentSyncService::class);

        // TEST A, B, C — suspended, graduated, withdrawn via syncStudent()
        $suspended = Student::create(['id' => 'st-susp', 'university_id' => '20261001', 'name' => 'موقوف', 'academic_level' => 4, 'department_id' => $dept->id, 'enrollment_status' => 'suspended']);
        $graduated = Student::create(['id' => 'st-grad', 'university_id' => '20261002', 'name' => 'متخرج', 'academic_level' => 4, 'department_id' => $dept->id, 'enrollment_status' => 'graduated']);
        $withdrawn = Student::create(['id' => 'st-with', 'university_id' => '20261003', 'name' => 'منسحب', 'academic_level' => 4, 'department_id' => $dept->id, 'enrollment_status' => 'withdrawn']);

        $service->syncStudent($suspended);
        $service->syncStudent($graduated);
        $service->syncStudent($withdrawn);

        // TEST D — Soft-deleted student passed as stale active model
        $deletedSt = Student::create(['id' => 'st-del', 'university_id' => '20261004', 'name' => 'محذوف', 'academic_level' => 4, 'department_id' => $dept->id, 'enrollment_status' => 'active']);
        $staleActiveCopy = Student::findOrFail($deletedSt->id);
        $deletedSt->delete();
        $service->syncStudent($staleActiveCopy);

        // TEST E — Stale active model updated to suspended in DB before syncStudent()
        $becameInactive = Student::create(['id' => 'st-stale-inact', 'university_id' => '20261005', 'name' => 'تحول لموقوف', 'academic_level' => 4, 'department_id' => $dept->id, 'enrollment_status' => 'active']);
        $staleActiveModel = Student::findOrFail($becameInactive->id);
        $becameInactive->update(['enrollment_status' => 'suspended']);
        $service->syncStudent($staleActiveModel);

        // TEST F — syncStudentForTerm() also blocks inactive and soft-deleted students
        $service->syncStudentForTerm($suspended, $this->term);
        $service->syncStudentForTerm($staleActiveCopy, $this->term);
        $service->syncStudentForTerm($staleActiveModel, $this->term);

        // TEST G — maybeEnroll() defense-in-depth directly enforces active + non-deleted state
        $maybeEnroll = new \ReflectionMethod(EnrollmentSyncService::class, 'maybeEnroll');
        $maybeEnroll->setAccessible(true);
        $maybeEnroll->invoke($service, $suspended, $offering->id);
        $maybeEnroll->invoke($service, $graduated, $offering->id);
        $maybeEnroll->invoke($service, $withdrawn, $offering->id);
        $maybeEnroll->invoke($service, $staleActiveCopy, $offering->id);
        $maybeEnroll->invoke($service, $staleActiveModel, $offering->id);

        $this->assertEquals(0, OfferingEnrollment::withTrashed()->count());
    }

    public function test_student_update_to_inactive_preserves_existing_enrollments_and_blocks_new_ones(): void
    {
        [$dept, $offering1] = $this->createMatchingOffering();
        $service = app(EnrollmentSyncService::class);

        // Active student gets enrolled in offering1 + TEST K idempotency
        $student = Student::create(['id' => 'st-upd', 'university_id' => '20262001', 'name' => 'طالب محدث', 'academic_level' => 4, 'department_id' => $dept->id, 'enrollment_status' => 'active']);
        $service->syncStudent($student);
        $service->syncStudent($student);
        $this->assertEquals(1, OfferingEnrollment::where('student_id', $student->id)->count());

        // Add a second matching offering after student becomes suspended
        $course2 = Course::create(['id' => 'c-att7-2', 'code' => 'CS771', 'name' => 'مادة ثانية']);
        $offering2 = CourseOffering::create(['id' => 'off-att7-2', 'course_id' => $course2->id, 'term_id' => $this->term->id]);
        $rule2 = ScheduleRule::create([
            'id' => 'rule-att7-2',
            'offering_id' => $offering2->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => 'r-att7',
            'weekday' => 'sun',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'academic_levels' => [4],
        ]);
        $rule2->departments()->attach($dept->id);

        // TEST H & I — Update student via StudentController to suspended -> triggers syncStudent(), preserves offering1, blocks offering2
        $this->withHeader('X-Device-Token', $this->token)
            ->patchJson("/api/students/{$student->id}", ['enrollment_status' => 'suspended'])
            ->assertStatus(200);

        $this->assertDatabaseHas('enrollments_offering', [
            'student_id' => $student->id,
            'offering_id' => $offering1->id,
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseMissing('enrollments_offering', [
            'student_id' => $student->id,
            'offering_id' => $offering2->id,
        ]);

        // TEST J — Sticky removed enrollment remains removed even if student becomes active again
        $en1 = OfferingEnrollment::where('student_id', $student->id)->where('offering_id', $offering1->id)->firstOrFail();
        $en1->update(['status' => 'removed']);

        $this->withHeader('X-Device-Token', $this->token)
            ->patchJson("/api/students/{$student->id}", ['enrollment_status' => 'active'])
            ->assertStatus(200);

        $this->assertEquals('removed', $en1->fresh()->status);
        $this->assertEquals(1, OfferingEnrollment::where('student_id', $student->id)->where('offering_id', $offering1->id)->count());
        $this->assertDatabaseHas('enrollments_offering', [
            'student_id' => $student->id,
            'offering_id' => $offering2->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);
    }
}
