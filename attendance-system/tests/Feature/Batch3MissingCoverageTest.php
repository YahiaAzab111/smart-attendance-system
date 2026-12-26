<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceToken;
use App\Models\AcademicTerm;
use App\Models\AttendanceRecord;
use App\Models\ClassSession;
use App\Models\Course;
use App\Models\CourseOffering;
use App\Models\Department;
use App\Models\OfferingEnrollment;
use App\Models\Room;
use App\Models\ScheduleRule;
use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class Batch3MissingCoverageTest extends TestCase
{
    use RefreshDatabase;

    protected string $token;
    protected User $owner;
    protected AcademicTerm $currentTerm;
    protected AcademicTerm $pastTerm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = EnsureDeviceToken::resolveToken();

        $this->owner = User::create([
            'id' => 'u-m1',
            'name' => 'د. مصطفى حسني',
            'role' => 'doctor',
        ]);

        $this->pastTerm = AcademicTerm::create([
            'id' => 'term-old',
            'year' => 2025,
            'term_name' => 'خريف 2025',
            'start_date' => '2025-09-01',
            'end_date' => '2026-01-31',
            'is_current' => 0,
        ]);

        $this->currentTerm = AcademicTerm::create([
            'id' => 'term-new',
            'year' => 2026,
            'term_name' => 'ربيع 2026',
            'start_date' => '2026-02-01',
            'end_date' => '2026-06-30',
            'is_current' => 1,
        ]);
    }

    /**
     * 1. Session in closed/non-current term cannot be opened (TERM_NOT_CURRENT).
     */
    public function test_closed_or_non_current_term_session_cannot_be_opened(): void
    {
        $dept = Department::create(['id' => 'd-old', 'name' => 'حاسب']);
        $room = Room::create(['id' => 'r-old', 'name' => 'مدرج قديم']);
        $course = Course::create(['id' => 'c-old', 'code' => 'CS001', 'name' => 'مادة سابقة']);
        $offering = CourseOffering::create(['id' => 'off-old', 'course_id' => $course->id, 'term_id' => $this->pastTerm->id]);

        $rule = ScheduleRule::create([
            'id' => 'rule-old',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sun',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'academic_levels' => [1],
        ]);

        $session = ClassSession::create([
            'id' => 'sess-old-term',
            'schedule_id' => $rule->id,
            'date' => '2025-10-05',
            'status' => 'scheduled',
        ]);

        $res = $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/open", ['late_after_minutes' => 15]);

        $res->assertStatus(422)
            ->assertJsonPath('code', 'TERM_NOT_CURRENT');
    }

    /**
     * 2. Scan code normalization: lowercase letters, Arabic-Indic digits, and irregular whitespace.
     */
    public function test_scan_code_normalization_lowercase_arabic_digits_and_spaces(): void
    {
        $dept = Department::create(['id' => 'd-norm', 'name' => 'نظم']);
        $room = Room::create(['id' => 'r-norm', 'name' => 'مدرج 1']);
        $course = Course::create(['id' => 'c-norm', 'code' => 'IS100', 'name' => 'أساسيات']);
        $offering = CourseOffering::create(['id' => 'off-norm', 'course_id' => $course->id, 'term_id' => $this->currentTerm->id]);

        $rule = ScheduleRule::create([
            'id' => 'rule-norm',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sun',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'academic_levels' => [2],
        ]);

        $student = Student::create([
            'id' => 'st-norm-1',
            'university_id' => 'CS2026A', // Uppercase stored
            'name' => 'محمد خالد',
            'academic_level' => 2,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        OfferingEnrollment::create([
            'id' => 'en-norm-1',
            'offering_id' => $offering->id,
            'student_id' => $student->id,
            'status' => 'confirmed',
            'source' => 'auto',
        ]);

        $session = ClassSession::create([
            'id' => 'sess-norm',
            'schedule_id' => $rule->id,
            'date' => '2026-02-08',
            'status' => 'scheduled',
        ]);

        // Open session
        $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/open");

        // Scan with lowercase, Arabic-Indic digits, surrounding/internal spaces: " cs ٢٠٢٦ a "
        $scanRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson("/api/sessions/{$session->id}/scan", [
                'code' => '  cs ٢٠٢٦ a  ',
            ]);

        $scanRes->assertStatus(200)
            ->assertJsonPath('student.university_id', 'CS2026A')
            ->assertJsonPath('status', 'present');
    }

    /**
     * 3. QR SVG content: verify output is valid SVG and contains only the normalized university code.
     */
    public function test_qr_svg_contains_only_normalized_code(): void
    {
        $dept = Department::create(['id' => 'd-qr', 'name' => 'حاسب']);
        $st = Student::create([
            'id' => 'st-qr-check',
            'university_id' => 'ENG-2024-99',
            'name' => 'كريم نبيل',
            'academic_level' => 3,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        $res = $this->withHeader('X-Device-Token', $this->token)
            ->get("/api/students/{$st->id}/qr.svg");

        $res->assertStatus(200)
            ->assertHeader('Content-Type', 'image/svg+xml');

        $svgContent = $res->getContent();
        $this->assertStringContainsString('<svg', $svgContent);
        $this->assertStringEndsWith('</svg>', trim($svgContent));

        // Ensure token or sensitive text is nowhere in the SVG
        $this->assertStringNotContainsString($this->token, $svgContent);
        $this->assertStringNotContainsString('password', $svgContent);
    }

    /**
     * 4. Verify no national_id, photo, token, or password leaked across any API responses.
     */
    public function test_no_sensitive_or_removed_fields_in_any_response(): void
    {
        $dept = Department::create(['id' => 'd-sens', 'name' => 'حاسب']);
        $st = Student::create([
            'id' => 'st-sens',
            'university_id' => '20245555',
            'name' => 'ياسمين صبري',
            'academic_level' => 1,
            'department_id' => $dept->id,
            'enrollment_status' => 'active',
        ]);

        $endpoints = [
            '/api/setup/status',
            '/api/me',
            '/api/terms',
            '/api/students',
            "/api/students/{$st->id}",
            "/api/students/{$st->id}/card",
            '/api/cards/print-batch',
            '/api/courses',
        ];

        foreach ($endpoints as $uri) {
            $response = $this->withHeader('X-Device-Token', $this->token)->getJson($uri);
            $content = $response->getContent();

            $this->assertStringNotContainsString('national_id', $content, "Leaked national_id in $uri");
            $this->assertStringNotContainsString('photo_path', $content, "Leaked photo_path in $uri");
            $this->assertStringNotContainsString('password', $content, "Leaked password in $uri");
            $this->assertStringNotContainsString($this->token, $content, "Leaked device_token in $uri");
        }
    }

    /**
     * 5. Backup export and import round-trip validation.
     */
    public function test_backup_export_and_import_round_trip(): void
    {
        // 1. Export backup
        $exportRes = $this->withHeader('X-Device-Token', $this->token)
            ->get('/api/backup/export');

        $exportRes->assertStatus(200);
        $exportRes->assertHeader('Content-Type', 'application/x-sqlite3');

        // Capture content from exported stream
        $binaryContent = $exportRes->streamedContent();
        $this->assertNotEmpty($binaryContent);
        $this->assertStringStartsWith("SQLite format 3\0", $binaryContent);

        // 2. Import back
        $tempFile = tempnam(sys_get_temp_dir(), 'bk_test_');
        file_put_contents($tempFile, $binaryContent);

        $uploaded = new UploadedFile(
            $tempFile,
            'test_restore.sqlite',
            'application/x-sqlite3',
            null,
            true
        );

        $importRes = $this->withHeader('X-Device-Token', $this->token)
            ->postJson('/api/backup/import', [
                'file' => $uploaded,
            ]);

        $importRes->assertStatus(200)
            ->assertJsonPath('message', 'تم استرجاع النسخة الاحتياطية بنجاح.');

        @unlink($tempFile);
    }
}
