<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceToken;
use App\Models\AcademicTerm;
use App\Models\Course;
use App\Models\CourseOffering;
use App\Models\Department;
use App\Models\Room;
use App\Models\ScheduleRule;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ImportsAndCoursesTest extends TestCase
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
            'id' => 'user-imp',
            'name' => 'د. أشرف',
            'role' => 'doctor',
        ]);

        $this->term = AcademicTerm::create([
            'id' => 'term-imp',
            'year' => 2026,
            'term_name' => 'الترم الحالي',
            'start_date' => '2026-09-01',
            'end_date' => '2027-01-30',
            'is_current' => 1,
        ]);
    }

    public function test_schedule_import_with_dry_run_and_warnings(): void
    {
        $csv = "المادة,كود المادة,النوع,الفرقة,التخصص,اليوم,من,إلى,القاعة\n" .
               "برمجة هيكلية,CS101,محاضرة,1،2,عام,السبت,08:30,10:30,مدرج 5\n";

        $file = UploadedFile::fake()->createWithContent('schedule.csv', $csv);

        // Dry run
        $dryRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/schedule/import?dry_run=1', [
                'file' => $file,
            ]);

        $dryRes->assertStatus(200)
            ->assertJson([
                'has_errors' => false,
                'dry_run' => true,
                'slots_count' => 1,
            ]);

        // Nothing created yet
        $this->assertDatabaseMissing('courses', ['code' => 'CS101']);

        // Actual import
        $file2 = UploadedFile::fake()->createWithContent('schedule.csv', $csv);
        $realRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/schedule/import', [
                'file' => $file2,
            ]);

        $realRes->assertStatus(200)
            ->assertJson([
                'has_errors' => false,
                'dry_run' => false,
                'slots_count' => 1,
            ]);

        $this->assertDatabaseHas('courses', ['code' => 'CS101']);
        $this->assertDatabaseHas('rooms', ['name' => 'مدرج 5']);
        $this->assertDatabaseHas('rules_schedule', [
            'type' => 'lecture',
            'weekday' => 'sat',
            'start_time' => '08:30',
            'end_time' => '10:30',
        ]);
    }

    public function test_schedule_xlsx_with_datetime_cells_and_dry_run_without_term(): void
    {
        // Remove current term to verify dry_run still previews cleanly during Setup
        AcademicTerm::query()->delete();

        $tmpPath = sys_get_temp_dir() . '/test_dt_' . uniqid() . '.xlsx';
        $writer = new \OpenSpout\Writer\XLSX\Writer();
        $writer->openToFile($tmpPath);
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues(['المادة', 'كود المادة', 'النوع', 'الفرقة', 'التخصص', 'اليوم', 'من', 'إلى', 'القاعة']));
        $timeStyle = new \OpenSpout\Common\Entity\Style\Style(format: 'hh:mm');
        $durationStyle = new \OpenSpout\Common\Entity\Style\Style(format: '[hh]:mm');

        $writer->addRow(new \OpenSpout\Common\Entity\Row([
            \OpenSpout\Common\Entity\Cell::fromValue('شبكات الحاسب'),
            \OpenSpout\Common\Entity\Cell::fromValue('CS310'),
            \OpenSpout\Common\Entity\Cell::fromValue('محاضرة'),
            \OpenSpout\Common\Entity\Cell::fromValue(3),
            \OpenSpout\Common\Entity\Cell::fromValue('حاسب'),
            \OpenSpout\Common\Entity\Cell::fromValue('الأحد'),
            \OpenSpout\Common\Entity\Cell::fromValue(new \DateTimeImmutable('1899-12-30 09:00:00'), $timeStyle),
            \OpenSpout\Common\Entity\Cell::fromValue(new \DateInterval('PT11H'), $durationStyle),
            \OpenSpout\Common\Entity\Cell::fromValue('مدرج 1'),
        ]));
        $writer->close();

        $uploaded = new UploadedFile(
            $tmpPath,
            'schedule_dt.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $res = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/schedule/import?dry_run=1', ['file' => $uploaded]);

        @unlink($tmpPath);

        $res->assertStatus(200)
            ->assertJson([
                'has_errors' => false,
                'dry_run' => true,
                'slots_count' => 1,
            ]);
    }

    public function test_students_import_upsert_and_auto_enrollment(): void
    {
        // Set up offering & slot for level 3
        $course = Course::create(['id' => 'c-db', 'code' => 'CS302', 'name' => 'قواعد بيانات']);
        $offering = CourseOffering::create(['id' => 'off-db', 'course_id' => $course->id, 'term_id' => $this->term->id]);
        $room = Room::create(['id' => 'r-db', 'name' => 'مدرج 1']);

        $rule = ScheduleRule::create([
            'id' => 'rule-db',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sun',
            'start_time' => '10:00',
            'end_time' => '12:00',
            'academic_levels' => [3],
        ]);

        $csv = "الاسم,الكود الجامعي,الفرقة,التخصص,المادة,الإيميل\n" .
               "محمود عبد الله,20240055,الثالثة,حاسب,,m@univ.edu\n";

        $file = UploadedFile::fake()->createWithContent('students.csv', $csv);

        $res = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/students/import', [
                'file' => $file,
            ]);

        $res->assertStatus(200)
            ->assertJson([
                'has_errors' => false,
                'new_students' => 1,
            ]);

        $this->assertDatabaseHas('students', [
            'university_id' => '20240055',
            'academic_level' => 3,
        ]);

        // Auto enrollment must have been created
        $student = Student::where('university_id', '20240055')->first();
        $this->assertDatabaseHas('enrollments_offering', [
            'offering_id' => $offering->id,
            'student_id' => $student->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);
    }

    public function test_schedule_and_students_import_preserve_multiword_arabic_specializations_and_first_year(): void
    {
        $scheduleCsv = "المادة,كود المادة,النوع,الفرقة,التخصص,اليوم,من,إلى,القاعة\n" .
            "ذكاء اصطناعي,CS401,محاضرة,الأولى، الرابعة,علوم حاسب، نظم معلومات,السبت,08:30,10:30,مدرج 1\n";

        $schedRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/schedule/import', [
                'file' => UploadedFile::fake()->createWithContent('sched_ar.csv', $scheduleCsv),
            ]);

        $schedRes->assertStatus(200)
            ->assertJson(['has_errors' => false, 'slots_count' => 1]);

        $this->assertDatabaseHas('departments', ['name' => 'علوم حاسب']);
        $this->assertDatabaseHas('departments', ['name' => 'نظم معلومات']);
        $this->assertDatabaseMissing('departments', ['name' => 'عل']);
        $this->assertDatabaseMissing('departments', ['name' => 'م']);

        $studentsCsv = "الاسم,الكود الجامعي,الفرقة,التخصص,المادة,الإيميل\n" .
            "يحيى أشرف,20270001,الأولى,علوم حاسب,,y@univ.edu\n" .
            "سما أشرف,20270002,الرابعة,نظم معلومات,,s@univ.edu\n";

        $studRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/students/import', [
                'file' => UploadedFile::fake()->createWithContent('stud_ar.csv', $studentsCsv),
            ]);

        $studRes->assertStatus(200)
            ->assertJson(['has_errors' => false, 'new_students' => 2]);

        $offering = CourseOffering::where('term_id', $this->term->id)->firstOrFail();
        $s1 = Student::where('university_id', '20270001')->firstOrFail();
        $s2 = Student::where('university_id', '20270002')->firstOrFail();

        $this->assertEquals(1, $s1->academic_level);
        $this->assertEquals(4, $s2->academic_level);
        $this->assertDatabaseHas('enrollments_offering', [
            'offering_id' => $offering->id,
            'student_id' => $s1->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);
        $this->assertDatabaseHas('enrollments_offering', [
            'offering_id' => $offering->id,
            'student_id' => $s2->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);
    }

    public function test_schedule_import_rejects_conflict_with_existing_db_slot_and_matches_arabic_course_name(): void
    {
        $course = Course::create(['id' => 'c-sig', 'code' => 'ر469', 'name' => 'معالجة الإشارات']);
        $offering = CourseOffering::create(['id' => 'off-sig', 'course_id' => $course->id, 'term_id' => $this->term->id]);
        $room = Room::create(['id' => 'r-sig', 'name' => 'مدرج 1']);

        ScheduleRule::create([
            'id' => 'rule-sig',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'thu',
            'start_time' => '10:00',
            'end_time' => '12:00',
            'academic_levels' => [4],
        ]);

        // Overlapping slot on Thursday 11:00-13:00
        $conflictCsv = "المادة,كود المادة,النوع,الفرقة,التخصص,اليوم,من,إلى,القاعة\n" .
            "شبكات,CS402,محاضرة,4,عام,الخميس,11:00,13:00,مدرج 2\n";

        // Dry run should still succeed with warning (for replace-schedule preview flow)
        $dryRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/schedule/import?dry_run=1', [
                'file' => UploadedFile::fake()->createWithContent('conflict.csv', $conflictCsv),
            ]);
        $dryRes->assertStatus(200)->assertJson(['has_errors' => false]);
        $this->assertNotEmpty($dryRes->json('warnings'));

        // Actual import must reject with 422
        $realRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/schedule/import', [
                'file' => UploadedFile::fake()->createWithContent('conflict.csv', $conflictCsv),
            ]);
        $realRes->assertStatus(422)->assertJson(['has_errors' => true]);

        // Student import specifying Arabic course name with hamza/taa-marbuta without code
        $studCsv = "الاسم,الكود الجامعي,الفرقة,التخصص,المادة,الإيميل\n" .
            "نور أحمد,20270099,2,عام,معالجه الاشارات,\n";

        $studRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/students/import', [
                'file' => UploadedFile::fake()->createWithContent('stud_course_ar.csv', $studCsv),
            ]);
        $studRes->assertStatus(200)->assertJson(['has_errors' => false]);

        $st = Student::where('university_id', '20270099')->firstOrFail();
        $this->assertDatabaseHas('enrollments_offering', [
            'offering_id' => $offering->id,
            'student_id' => $st->id,
            'source' => 'manual',
            'status' => 'confirmed',
        ]);
    }

    public function test_courses_api_endpoints_and_manual_enrollment(): void
    {
        $course = Course::create(['id' => 'c-net', 'code' => 'CS305', 'name' => 'شبكات']);
        $offering = CourseOffering::create(['id' => 'off-net', 'course_id' => $course->id, 'term_id' => $this->term->id]);

        $student = Student::create([
            'id' => 's-net',
            'university_id' => '20248888',
            'name' => 'سامح علي',
            'academic_level' => 2,
            'enrollment_status' => 'active',
        ]);

        // 1. GET /api/courses
        $coursesRes = $this->withHeader('X-Device-Token', $this->token)
            ->getJson('/api/courses');

        $coursesRes->assertStatus(200)
            ->assertJsonPath('data.0.course_code', 'CS305');

        // 2. POST /api/courses/{offering}/students (manual enrollment by code)
        $enrollRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/courses/{$offering->id}/students", [
                'university_id' => '20248888',
            ]);

        $enrollRes->assertStatus(201)
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.status', 'confirmed');

        // 3. GET /api/courses/{offering}/students
        $listRes = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/courses/{$offering->id}/students");

        $listRes->assertStatus(200)
            ->assertJsonPath('data.0.university_id', '20248888');

        // 4. PATCH /api/enrollments/{id}
        $enrollmentId = $enrollRes->json('data.enrollment_id');
        $patchRes = $this->withHeader('X-Device-Token', $this->token)
            ->patchJson("/api/enrollments/{$enrollmentId}", [
                'status' => 'removed',
            ]);

        $patchRes->assertStatus(200)
            ->assertJsonPath('data.status', 'removed');
    }
}
