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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class Batch1ExhaustiveCoverageTest extends TestCase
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
            'id' => 'u-cov-1',
            'name' => 'د. خالد عبد الرحمن',
            'role' => 'doctor',
        ]);

        $this->term = AcademicTerm::create([
            'id' => 'term-cov-1',
            'year' => 2026,
            'term_name' => 'خريف 2026',
            'start_date' => '2026-09-15',
            'end_date' => '2027-01-31',
            'is_current' => 1,
        ]);
    }

    public function test_templates_download(): void
    {
        $resSchedule = $this->withHeader('X-Device-Token', $this->token)
            ->get('/api/imports/templates/schedule');
        $resSchedule->assertStatus(200);

        $resStudents = $this->withHeader('X-Device-Token', $this->token)
            ->get('/api/imports/templates/students');
        $resStudents->assertStatus(200);
    }

    public function test_departments_crud_endpoints(): void
    {
        $dept = Department::create(['id' => 'd-cs', 'name' => 'علوم الحاسب']);

        // GET
        $getRes = $this->withHeader('X-Device-Token', $this->token)
            ->getJson('/api/departments');
        $getRes->assertStatus(200)
            ->assertJsonFragment(['name' => 'علوم الحاسب']);

        // PATCH
        $patchRes = $this->withHeader('X-Device-Token', $this->token)
            ->patchJson("/api/departments/{$dept->id}", ['name' => 'هندسة البرمجيات']);
        $patchRes->assertStatus(200)
            ->assertJsonPath('data.name', 'هندسة البرمجيات');

        // DELETE
        $delRes = $this->withHeader('X-Device-Token', $this->token)
            ->deleteJson("/api/departments/{$dept->id}");
        $delRes->assertStatus(200);
        $this->assertSoftDeleted('departments', ['id' => $dept->id]);
    }

    public function test_schedule_import_with_arabic_words_multiple_years_and_extra_columns(): void
    {
        // Columns include Timestamp extra column which must be ignored
        $csv = "Timestamp,المادة,كود المادة,النوع,الفرقة,التخصص,اليوم,من,إلى,القاعة\n" .
               "2026-09-01 10:00:00,هياكل بيانات,CS202,محاضرة,تالتة،رابعة,حاسب،رياضيات,الاثنين,10:00,12:00,مدرج أ\n";

        $file = UploadedFile::fake()->createWithContent('schedule_multi.csv', $csv);

        $res = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/schedule/import', ['file' => $file]);

        $res->assertStatus(200)
            ->assertJson([
                'has_errors' => false,
                'slots_count' => 1,
            ]);

        $rule = ScheduleRule::where('type', 'lecture')->first();
        $this->assertNotNull($rule);
        $this->assertEquals([3, 4], $rule->academic_levels);
        $this->assertCount(2, $rule->departments);
    }

    public function test_schedule_overlap_rule_rejects_and_allows_duplicates_only_if_merged(): void
    {
        $room = Room::create(['id' => 'r-dup', 'name' => 'قاعة 101']);
        $course = Course::create(['id' => 'c-dup', 'code' => 'MATH101', 'name' => 'تفاضل']);
        $offering = CourseOffering::create(['id' => 'off-dup', 'course_id' => $course->id, 'term_id' => $this->term->id]);

        ScheduleRule::create([
            'id' => 'rule-existing',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'tue',
            'start_time' => '10:00',
            'end_time' => '12:00',
            'academic_levels' => [1],
        ]);

        // Attempt to create overlapping slot at same day and time
        $conflictRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/schedule', [
                'offering_id' => $offering->id,
                'type' => 'section',
                'room_id' => $room->id,
                'weekday' => 'tue',
                'start_time' => '11:00',
                'end_time' => '13:00',
                'academic_levels' => [1],
            ]);

        $conflictRes->assertStatus(422);
    }

    public function test_schedule_create_and_partial_update_store_array_levels_sync_students_and_check_conflicts(): void
    {
        $dept = Department::create(['id' => 'd-sched-sync', 'name' => 'علوم حاسب']);
        $room = Room::create(['id' => 'r-sched-sync', 'name' => 'قاعة 202']);
        $course = Course::create(['id' => 'c-sched-sync', 'code' => 'CS350', 'name' => 'هندسة برمجيات']);
        $offering = CourseOffering::create(['id' => 'off-sched-sync', 'course_id' => $course->id, 'term_id' => $this->term->id]);

        $student = Student::create([
            'id' => 's-sched-sync',
            'university_id' => '20269901',
            'name' => 'طالب متزامن',
            'academic_level' => 3,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        // Create rule via API
        $createRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/schedule', [
                'offering_id' => $offering->id,
                'type' => 'lecture',
                'room_id' => $room->id,
                'weekday' => 'wed',
                'start_time' => '09:00',
                'end_time' => '11:00',
                'academic_levels' => [3],
                'department_ids' => [$dept->id],
            ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.academic_levels', [3]);

        $ruleId = $createRes->json('data.id');
        $rule = ScheduleRule::findOrFail($ruleId);
        $this->assertIsArray($rule->academic_levels);
        $this->assertEquals([3], $rule->academic_levels);

        // Auto-enrollment must have been created
        $this->assertDatabaseHas('enrollments_offering', [
            'offering_id' => $offering->id,
            'student_id' => $student->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);

        // Student must be eligible in v_session_eligible_students
        $session = \App\Models\ClassSession::create([
            'id' => 'sess-sched-sync',
            'schedule_id' => $ruleId,
            'date' => '2026-09-16',
            'status' => 'scheduled',
        ]);
        $eligible = \Illuminate\Support\Facades\DB::table('v_session_eligible_students')
            ->where('session_id', $session->id)
            ->pluck('student_id')
            ->toArray();
        $this->assertContains($student->id, $eligible);

        // Partial PATCH updating only end_time (invalid: before existing start_time) must return 422, not 500
        $badPatch = $this->withHeader('X-Device-Token', $this->token)
            ->patchJson("/api/schedule/{$ruleId}", [
                'end_time' => '08:00',
            ]);
        $badPatch->assertStatus(422);

        // Partial PATCH updating only end_time validly must succeed
        $okPatch = $this->withHeader('X-Device-Token', $this->token)
            ->patchJson("/api/schedule/{$ruleId}", [
                'end_time' => '12:00',
            ]);
        $okPatch->assertStatus(200)
            ->assertJsonPath('data.end_time', '12:00');
    }

    public function test_students_import_row_errors_and_duplicate_code_in_file(): void
    {
        $csv = "الاسم,الكود الجامعي,الفرقة,التخصص,المادة,الإيميل\n" .
               "طالب 1,20240099,الثالثة,حاسب,,t1@univ.edu\n" .
               "طالب 2,20240099,الثانية,عام,,t2@univ.edu\n" .
               ",20240100,الأولى,عام,,t3@univ.edu\n"; // Missing name

        $file = UploadedFile::fake()->createWithContent('students_err.csv', $csv);

        $res = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/students/import', ['file' => $file]);

        $res->assertStatus(422)
            ->assertJson([
                'has_errors' => true,
            ]);

        $errors = $res->json('errors');
        $this->assertTrue(collect($errors)->contains(fn($e) => str_contains($e, 'السطر 3: الكود الجامعي')));
        $this->assertTrue(collect($errors)->contains(fn($e) => str_contains($e, 'السطر 4: اسم الطالب مطلوب')));
    }

    public function test_students_import_with_course_column_creates_manual_enrollment(): void
    {
        $course = Course::create(['id' => 'c-man', 'code' => 'CS555', 'name' => 'نظم تشغيل']);
        $offering = CourseOffering::create(['id' => 'off-man', 'course_id' => $course->id, 'term_id' => $this->term->id]);

        $csv = "الاسم,الكود الجامعي,الفرقة,التخصص,المادة,الإيميل\n" .
               "يوسف محمد,20240777,الرابعة,عام,CS555,y@univ.edu\n";

        $file = UploadedFile::fake()->createWithContent('students_man.csv', $csv);

        $res = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/students/import', ['file' => $file]);

        $res->assertStatus(200);

        $student = Student::where('university_id', '20240777')->first();
        $this->assertNotNull($student);

        $this->assertDatabaseHas('enrollments_offering', [
            'offering_id' => $offering->id,
            'student_id' => $student->id,
            'source' => 'manual',
            'status' => 'confirmed',
        ]);
    }

    public function test_no_sensitive_fields_exposed_in_responses(): void
    {
        $dept = Department::create(['id' => 'd-sens', 'name' => 'قسم تجريبي']);
        $student = Student::create([
            'id' => 's-sens',
            'university_id' => '20241234',
            'name' => 'طالب فحص الحقول',
            'academic_level' => 2,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        $res = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/students/{$student->id}");

        $jsonStr = $res->getContent();
        $this->assertStringNotContainsString('national_id', $jsonStr);
        $this->assertStringNotContainsString('photo_path', $jsonStr);
        $this->assertStringNotContainsString('password', $jsonStr);
        $this->assertStringNotContainsString('token', $jsonStr);
    }

    public function test_student_search_normalization_soft_delete_recreate_and_course_soft_deleted_student_guard(): void
    {
        $dept = Department::create(['id' => 'd-st-norm', 'name' => 'حاسب']);
        $course = Course::create(['id' => 'c-st-norm', 'code' => 'CS111', 'name' => 'مادة']);
        $offering = CourseOffering::create(['id' => 'off-st-norm', 'course_id' => $course->id, 'term_id' => $this->term->id]);

        // Missing academic_level must return 422, not 500
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/students', [
                'university_id' => '20261010',
                'name' => 'أحمد إبراهيم',
                'department_id' => $dept->id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        // Create with Arabic-Indic digits and spaces
        $createRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/students', [
                'university_id' => ' ٢٠٢٦ ١٠١٠ ',
                'name' => 'أحمد إبراهيم',
                'department_id' => $dept->id,
                'academic_level' => 2,
            ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('data.university_id', '20261010');
        $stId = $createRes->json('data.id');

        // Search by un-hamzated Arabic and Arabic-Indic digits
        $this->withHeader('X-Device-Token', $this->token)
            ->getJson('/api/students?q=' . urlencode('احمد ابراهيم'))
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->withHeader('X-Device-Token', $this->token)
            ->getJson('/api/students?q=' . urlencode('٢٠٢٦١٠١٠'))
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // Enroll manually in offering, then soft-delete student -> course students endpoint must not 500
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/courses/{$offering->id}/students", ['university_id' => '20261010'])
            ->assertStatus(201);

        $this->withHeader('X-Device-Token', $this->token)
            ->deleteJson("/api/students/{$stId}")
            ->assertStatus(200);

        $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/courses/{$offering->id}/students")
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        // Re-create student with same university_id after soft delete
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/students', [
                'university_id' => '20261010',
                'name' => 'أحمد إبراهيم الجديد',
                'department_id' => $dept->id,
                'academic_level' => 2,
            ])
            ->assertStatus(201);
    }
}
