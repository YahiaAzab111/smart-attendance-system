<?php

namespace Tests\Feature;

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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SessionRecordsSearchTest extends TestCase
{
    use RefreshDatabase;

    protected string $token;
    protected User $owner;
    protected AcademicTerm $term;
    protected Department $dept;
    protected ClassSession $sessionA;
    protected ClassSession $sessionB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = EnsureDeviceToken::resolveToken();

        $this->owner = User::create(['id' => 'u-rec', 'name' => 'د. بحث', 'role' => 'doctor']);
        $this->term = AcademicTerm::create([
            'id' => 't-rec',
            'year' => 2026,
            'term_name' => 'خريف 2026',
            'start_date' => '2026-09-01',
            'end_date' => '2027-01-31',
            'is_current' => 1,
        ]);
        $this->dept = Department::create(['id' => 'd-rec', 'name' => 'علوم حاسب']);
        $room = Room::create(['id' => 'r-rec', 'name' => 'مدرج 1']);
        $course = Course::create(['id' => 'c-rec', 'code' => 'CS510', 'name' => 'نظم قواعد البيانات']);
        $offering = CourseOffering::create(['id' => 'off-rec', 'course_id' => $course->id, 'term_id' => $this->term->id]);
        $rule = ScheduleRule::create([
            'id' => 'rule-rec',
            'offering_id' => $offering->id,
            'type' => 'lecture',
            'instructor_id' => $this->owner->id,
            'room_id' => $room->id,
            'weekday' => 'sat',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'academic_levels' => [4],
        ]);

        $this->sessionA = ClassSession::create([
            'id' => 'sess-rec-a',
            'schedule_id' => $rule->id,
            'date' => '2026-09-05',
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $this->sessionB = ClassSession::create([
            'id' => 'sess-rec-b',
            'schedule_id' => $rule->id,
            'date' => '2026-09-12',
            'status' => 'open',
            'opened_at' => now(),
        ]);
    }

    public function test_session_records_search_arabic_digits_soft_deletes_and_cross_session_isolation(): void
    {
        // Students in Session A
        $s1 = Student::create([
            'id' => 'st-rec-1',
            'university_id' => 'CS2026A',
            'name' => 'أحمد إبراهيم مصطفى',
            'academic_level' => 4,
            'department_id' => $this->dept->id,
            'enrollment_status' => 'active',
        ]);
        $s2 = Student::create([
            'id' => 'st-rec-2',
            'university_id' => '20260002',
            'name' => 'فاطمة الزهراء علي',
            'academic_level' => 4,
            'department_id' => $this->dept->id,
            'enrollment_status' => 'active',
        ]);
        $sSoftStudent = Student::create([
            'id' => 'st-rec-soft',
            'university_id' => '20260003',
            'name' => 'أحمد محذوف',
            'academic_level' => 4,
            'department_id' => $this->dept->id,
            'enrollment_status' => 'active',
        ]);
        $sSoftRecord = Student::create([
            'id' => 'st-rec-softrec',
            'university_id' => '20260004',
            'name' => 'أحمد سجل محذوف',
            'academic_level' => 4,
            'department_id' => $this->dept->id,
            'enrollment_status' => 'active',
        ]);

        // Student only in Session B (cross-session isolation)
        $sOtherSession = Student::create([
            'id' => 'st-rec-other',
            'university_id' => '20260005',
            'name' => 'أحمد جلسة أخرى',
            'academic_level' => 4,
            'department_id' => $this->dept->id,
            'enrollment_status' => 'active',
        ]);

        // Student with zero attendance records
        Student::create([
            'id' => 'st-rec-norec',
            'university_id' => '20260006',
            'name' => 'أحمد بدون سجل',
            'academic_level' => 4,
            'department_id' => $this->dept->id,
            'enrollment_status' => 'active',
        ]);

        AttendanceRecord::create(['id' => 'ra-1', 'session_id' => $this->sessionA->id, 'student_id' => $s1->id, 'status' => 'present', 'method' => 'qr', 'scanned_at' => now()]);
        AttendanceRecord::create(['id' => 'ra-2', 'session_id' => $this->sessionA->id, 'student_id' => $s2->id, 'status' => 'pending']);
        AttendanceRecord::create(['id' => 'ra-soft-st', 'session_id' => $this->sessionA->id, 'student_id' => $sSoftStudent->id, 'status' => 'present', 'method' => 'qr', 'scanned_at' => now()]);
        $deletedRec = AttendanceRecord::create(['id' => 'ra-soft-rec', 'session_id' => $this->sessionA->id, 'student_id' => $sSoftRecord->id, 'status' => 'present', 'method' => 'qr', 'scanned_at' => now()]);
        AttendanceRecord::create(['id' => 'rb-1', 'session_id' => $this->sessionB->id, 'student_id' => $sOtherSession->id, 'status' => 'present', 'method' => 'qr', 'scanned_at' => now()]);

        // Soft-delete student & soft-delete record
        $sSoftStudent->delete();
        $deletedRec->delete();

        // TEST A, B, E, G, H — Arabic search (un-hamzated) matches only s1 in sessionA
        $resArabic = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/sessions/{$this->sessionA->id}/records?search=" . urlencode('احمد ابراهيم'));

        $resArabic->assertStatus(200)
            ->assertJsonStructure([
                'current_page',
                'data' => [['id', 'session_id', 'student_id', 'status', 'student' => ['id', 'university_id', 'name', 'department']]],
                'last_page',
                'per_page',
                'total',
            ])
            ->assertJsonPath('total', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.student.id', $s1->id);

        // Taa marbuta / alef normalization: "فاطمه" matches "فاطمة الزهراء علي"
        $resTaa = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/sessions/{$this->sessionA->id}/records?search=" . urlencode('فاطمه'));

        $resTaa->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.student.id', $s2->id);

        // TEST C — University ID search with lowercase, Arabic-Indic digits, Persian digits, and spaces
        $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/sessions/{$this->sessionA->id}/records?search=" . urlencode(' cs ٢٠٢٦ a '))
            ->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.student.id', $s1->id);

        $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/sessions/{$this->sessionA->id}/records?search=" . urlencode('۲۰۲۶۰۰۰۲'))
            ->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.student.id', $s2->id);

        // TEST E — Searching "أحمد" returns ONLY s1 (excludes soft-deleted student, soft-deleted record, sessionB student, no-record student)
        $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/sessions/{$this->sessionA->id}/records?search=" . urlencode('احمد'))
            ->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.student.id', $s1->id);

        // TEST G — Cross-session check on Session B returns only sOtherSession
        $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/sessions/{$this->sessionB->id}/records?search=" . urlencode('احمد'))
            ->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.student.id', $sOtherSession->id);
    }

    public function test_session_records_pagination_and_empty_session(): void
    {
        // TEST D — Pagination occurs after filtering
        for ($i = 1; $i <= 5; $i++) {
            $st = Student::create([
                'id' => "st-pg-{$i}",
                'university_id' => "2026100{$i}",
                'name' => "سارة محمود {$i}",
                'academic_level' => 4,
                'department_id' => $this->dept->id,
                'enrollment_status' => 'active',
            ]);
            AttendanceRecord::create([
                'id' => "ra-pg-{$i}",
                'session_id' => $this->sessionA->id,
                'student_id' => $st->id,
                'status' => $i <= 3 ? 'present' : 'absent',
            ]);
        }

        // Unrelated student who should not appear in filtered pagination
        $other = Student::create([
            'id' => 'st-pg-other',
            'university_id' => '20269999',
            'name' => 'مريم علي',
            'academic_level' => 4,
            'department_id' => $this->dept->id,
            'enrollment_status' => 'active',
        ]);
        AttendanceRecord::create([
            'id' => 'ra-pg-other',
            'session_id' => $this->sessionA->id,
            'student_id' => $other->id,
            'status' => 'present',
        ]);

        // Page 1 with per_page=2 searching "ساره" -> total=5, last_page=3, data=2
        $p1 = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/sessions/{$this->sessionA->id}/records?search=" . urlencode('ساره') . '&per_page=2&page=1');
        $p1->assertStatus(200)
            ->assertJsonPath('total', 5)
            ->assertJsonPath('last_page', 3)
            ->assertJsonCount(2, 'data');

        // Page 3 -> remaining 1 record
        $p3 = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/sessions/{$this->sessionA->id}/records?search=" . urlencode('ساره') . '&per_page=2&page=3');
        $p3->assertStatus(200)
            ->assertJsonPath('total', 5)
            ->assertJsonCount(1, 'data');

        // With status=present filter + search="ساره" -> total=3
        $filteredStatus = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/sessions/{$this->sessionA->id}/records?search=" . urlencode('ساره') . '&status=present&per_page=2');
        $filteredStatus->assertStatus(200)
            ->assertJsonPath('total', 3)
            ->assertJsonCount(2, 'data');

        // TEST F — Empty session returns valid empty paginated response
        $emptySess = ClassSession::create([
            'id' => 'sess-rec-empty',
            'schedule_id' => $this->sessionA->schedule_id,
            'date' => '2026-09-19',
            'status' => 'scheduled',
        ]);

        $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/sessions/{$emptySess->id}/records?search=" . urlencode('احمد'))
            ->assertStatus(200)
            ->assertJsonPath('total', 0)
            ->assertJsonCount(0, 'data');
    }

    public function test_session_records_search_does_not_load_all_students_on_5000_student_dataset(): void
    {
        $now = now()->toDateTimeString();
        $studentsBatch = [];
        $recordsBatch = [];

        for ($i = 1; $i <= 5020; $i++) {
            $id = "st-5k-{$i}";
            $isSoftDeleted = $i > 5000 ? $now : null;
            $name = $i <= 8 ? "أحمد إبراهيم {$i}" : "طالب قياسي {$i}";
            $uid = '2026' . str_pad((string)$i, 5, '0', STR_PAD_LEFT);

            $studentsBatch[] = [
                'id' => $id,
                'university_id' => $uid,
                'name' => $name,
                'email' => null,
                'department_id' => $this->dept->id,
                'academic_level' => 4,
                'enrollment_status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => $isSoftDeleted,
            ];

            if ($i <= 50 || ($i >= 5001 && $i <= 5005)) {
                $recordsBatch[] = [
                    'id' => "ra-5k-{$i}",
                    'student_id' => $id,
                    'session_id' => $this->sessionA->id,
                    'status' => 'present',
                    'created_at' => $now,
                    'updated_at' => $now,
                    'deleted_at' => null,
                ];
            } elseif ($i <= 300) {
                $recordsBatch[] = [
                    'id' => "rb-5k-{$i}",
                    'student_id' => $id,
                    'session_id' => $this->sessionB->id,
                    'status' => 'present',
                    'created_at' => $now,
                    'updated_at' => $now,
                    'deleted_at' => null,
                ];
            }

            if (count($studentsBatch) >= 500) {
                DB::table('students')->insert($studentsBatch);
                $studentsBatch = [];
            }
            if (count($recordsBatch) >= 500) {
                DB::table('records_attendance')->insert($recordsBatch);
                $recordsBatch = [];
            }
        }
        if ($studentsBatch) {
            DB::table('students')->insert($studentsBatch);
        }
        if ($recordsBatch) {
            DB::table('records_attendance')->insert($recordsBatch);
        }

        // Instrument SQL queries during the records search request
        DB::flushQueryLog();
        DB::enableQueryLog();

        $res = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/sessions/{$this->sessionA->id}/records?search=" . urlencode('احمد ابراهيم') . '&per_page=5');

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertStatus(200)
            ->assertJsonPath('total', 8)
            ->assertJsonPath('last_page', 2)
            ->assertJsonCount(5, 'data');

        // Verify query count is bounded (4 queries: count, paginated records, eager students, eager departments)
        $this->assertLessThanOrEqual(5, count($queries));

        // Verify NO full-table `select * from "students" where "students"."deleted_at" is null` (Student::all()) ran
        $fullStudentScan = collect($queries)->first(function ($q) {
            $sql = strtolower($q['query']);
            return str_contains($sql, 'from "students"') && !str_contains($sql, 'in (') && !str_contains($sql, 'records_attendance');
        });
        $this->assertNull($fullStudentScan, 'Detected un-scoped full students table query: ' . json_encode($queries));

        // Verify eager-loaded students query only fetched the 5 paginated IDs, not 5,020 rows
        $studentEagerQuery = collect($queries)->first(fn($q) => str_contains(strtolower($q['query']), 'from "students"') && str_contains(strtolower($q['query']), 'in ('));
        $this->assertNotNull($studentEagerQuery);
        $this->assertCount(5, $studentEagerQuery['bindings']);

        // Also verify Arabic-Indic university ID search across the 5,000-student DB
        $resId = $this->withHeader('X-Device-Token', $this->token)
            ->getJson("/api/sessions/{$this->sessionA->id}/records?search=" . urlencode('٢٠٢٦٠٠٠٠٥'));
        $resId->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.student.university_id', '202600005');
    }
}
