<?php

namespace App\Console\Commands;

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
use Illuminate\Console\Command;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Runs the full API lifecycle and saves real HTTP responses to storage/api-examples/
 * Usage:  php artisan app:generate-api-examples
 */
class GenerateApiExamples extends Command
{
    protected $signature   = 'app:generate-api-examples';
    protected $description = 'Run the full API scenario and capture real responses into storage/api-examples/';

    private string $token;
    private string $baseUrl = 'http://127.0.0.1:8000';

    // saved IDs for use across steps
    private string $termId;
    private string $offeringId;
    private string $studentId;
    private string $studentId2;
    private string $sessionId;
    private string $recordId;
    private string $ownerId;

    public function handle(): int
    {
        $outDir = storage_path('api-examples');
        if (!is_dir($outDir)) {
            mkdir($outDir, 0755, true);
        }

        $this->info('Reading device token…');
        $this->token = EnsureDeviceToken::resolveToken();
        $this->info("Token: {$this->token}");

        // ── Seed minimal data ─────────────────────────────────────────────────
        $this->info('Seeding minimal data…');
        $this->seedData();

        // ── Run every scenario ────────────────────────────────────────────────
        $scenarios = [
            '01_health'                      => fn() => $this->callApi('GET', '/api/health', noToken: true),
            '02_token_missing'               => fn() => $this->callApi('GET', '/api/setup/status', noToken: true),
            '03_token_wrong'                 => fn() => $this->callApi('GET', '/api/setup/status', token: 'bad-token'),
            '04_setup_status_before'         => fn() => $this->callApi('GET', '/api/setup/status'),
            '05_setup_post'                  => fn() => $this->callApi('POST', '/api/setup', [
                                                    'name' => 'أ.د. محمد مصطفى',
                                                    'role' => 'doctor',
                                               ]),
            '06_setup_duplicate'             => fn() => $this->callApi('POST', '/api/setup', [
                                                    'name' => 'آخر',
                                                    'role' => 'doctor',
                                               ]),
            '07_me_get'                      => fn() => $this->callApi('GET', '/api/me'),
            '08_terms_list'                  => fn() => $this->callApi('GET', '/api/terms'),
            '09_terms_create'                => fn() => $this->callApi('POST', '/api/terms', [
                                                    'year'       => 2026,
                                                    'term_name'  => 'ربيع 2026',
                                                    'start_date' => '2026-02-01',
                                                    'end_date'   => '2026-06-30',
                                               ]),
            '10_terms_make_current'          => function() {
                                                    $res = $this->callApi('POST', "/api/terms/{$this->termId}/make-current");
                                                    // Ensure our term is current for session opening
                                                    AcademicTerm::where('id', $this->termId)->update(['is_current' => 1]);
                                                    return $res;
                                               },
            '11_schedule_import_dry_run'     => fn() => $this->scheduleImportDryRun(),
            '12_schedule_import_errors'      => fn() => $this->scheduleImportErrors(),
            '13_schedule_import_success'     => fn() => $this->scheduleImportSuccess(),
            '14_students_import'             => fn() => $this->studentsImport(),
            '15_today'                       => fn() => $this->callApi('GET', '/api/today?date=2026-09-21'),
            '16_holidays_add'                => fn() => $this->callApi('POST', '/api/holidays', [
                                                    'from_date' => '2026-10-06',
                                                    'to_date'   => '2026-10-06',
                                                    'reason'    => 'إجازة أكتوبر',
                                               ]),
            '17_session_open'                => fn() => $this->callApi('POST', "/api/sessions/{$this->sessionId}/open", [
                                                    'late_after_minutes' => 15,
                                               ]),
            '18_scan_success'                => fn() => $this->callApi('POST', "/api/sessions/{$this->sessionId}/scan", [
                                                    'code' => '20240001',
                                               ]),
            '19_scan_not_found'              => fn() => $this->callApi('POST', "/api/sessions/{$this->sessionId}/scan", [
                                                    'code' => '99999999',
                                               ]),
            '20_scan_already_scanned'        => fn() => $this->callApi('POST', "/api/sessions/{$this->sessionId}/scan", [
                                                    'code' => '20240001',
                                               ]),
            '21_scan_not_eligible'           => fn() => $this->callApi('POST', "/api/sessions/{$this->sessionId}/scan", [
                                                    'code' => '20249999',
                                               ]),
            '22_scan_inactive'               => fn() => $this->callApi('POST', "/api/sessions/{$this->sessionId}/scan", [
                                                    'code' => '20248888',
                                               ]),
            '23_scan_normalization'          => fn() => $this->callApi('POST', "/api/sessions/{$this->sessionId}/scan", [
                                                    'code' => ' ٢٠٢٤٠٠٠٢ ',
                                               ]),
            '24_session_close'               => fn() => $this->callApi('POST', "/api/sessions/{$this->sessionId}/close"),
            '25_session_records'             => fn() => $this->callApi('GET', "/api/sessions/{$this->sessionId}/records"),
            '26_patch_record'                => fn() => $this->callApi('PATCH', "/api/records/{$this->recordId}", [
                                                    'status'      => 'absent',
                                                    'excuse_note' => 'عذر طبي معتمد',
                                               ]),
            '27_course_report'               => fn() => $this->callApi('GET', "/api/courses/{$this->offeringId}/report"),
            '28_audit_logs'                  => fn() => $this->callApi('GET', '/api/audit-logs'),
            '29_student_card'                => fn() => $this->callApi('GET', "/api/students/{$this->studentId}/card"),
            '30_backup_export'               => fn() => ['note' => 'binary SQLite file — not JSON, file downloaded as attendance-backup-YYYY-MM-DD-HHmm.sqlite'],
        ];

        foreach ($scenarios as $name => $fn) {
            $this->info("→ $name");
            try {
                $result = $fn();
                $path = "$outDir/$name.json";
                file_put_contents($path, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                $this->line("  saved: $path");
            } catch (\Throwable $e) {
                $this->error("  FAILED: " . $e->getMessage());
            }
        }

        $this->info('Done. Files in ' . $outDir);
        return 0;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function callApi(
        string  $method,
        string  $uri,
        array   $body    = [],
        bool    $noToken = false,
        ?string $token   = null,
    ): array {
        $headers = ['Accept' => 'application/json'];
        if (!$noToken) {
            $headers['X-Device-Token'] = $token ?? $this->token;
        }

        $request = HttpRequest::create(
            $this->baseUrl . $uri,
            $method,
            $method === 'GET' ? [] : $body,
            [],
            [],
            [],
            $method === 'GET' ? '' : json_encode($body),
        );

        foreach ($headers as $k => $v) {
            $request->headers->set($k, $v);
        }
        if ($method !== 'GET') {
            $request->headers->set('Content-Type', 'application/json');
        }

        $response = app()->handle($request);

        $status  = $response->getStatusCode();
        $content = $response->getContent();
        $decoded = json_decode($content, true);

        return [
            'request'  => [
                'method'  => $method,
                'url'     => $this->baseUrl . $uri,
                'headers' => $headers,
                'body'    => $body ?: null,
            ],
            'response' => [
                'status' => $status,
                'body'   => $decoded ?? $content,
            ],
        ];
    }

    // ── Seed ─────────────────────────────────────────────────────────────────

    private function seedData(): void
    {
        DB::statement('PRAGMA foreign_keys = OFF');

        // Owner
        $this->ownerId = Str::uuid()->toString();
        $user = User::first();
        if ($user) {
            $this->ownerId = $user->id;
        } else {
            User::create([
                'id' => $this->ownerId,
                'name' => 'أ.د. محمد مصطفى',
                'role' => 'doctor',
            ]);
        }

        // Term
        $term = AcademicTerm::where('year', 2026)->where('term_name', 'خريف 2026')->first();
        if ($term) {
            $this->termId = $term->id;
            $term->update(['is_current' => 1]);
        } else {
            $this->termId = Str::uuid()->toString();
            AcademicTerm::create([
                'id'         => $this->termId,
                'year'       => 2026,
                'term_name'  => 'خريف 2026',
                'start_date' => '2026-09-15',
                'end_date'   => '2027-01-31',
                'is_current' => 1,
            ]);
        }

        // Department
        $deptId = Str::uuid()->toString();
        Department::firstOrCreate(['name' => 'حاسبات'], ['id' => $deptId]);
        $dept = Department::where('name', 'حاسبات')->first();

        // Room
        $roomId = Str::uuid()->toString();
        Room::firstOrCreate(['name' => 'مدرج 1'], ['id' => $roomId]);
        $room = Room::where('name', 'مدرج 1')->first();

        // Course + Offering
        $courseId = Str::uuid()->toString();
        Course::firstOrCreate(['name' => 'مقدمة في الحاسبات'], ['id' => $courseId, 'code' => 'CS101']);
        $course = Course::where('name', 'مقدمة في الحاسبات')->first();

        $this->offeringId = Str::uuid()->toString();
        CourseOffering::firstOrCreate(
            ['course_id' => $course->id, 'term_id' => $this->termId],
            ['id' => $this->offeringId]
        );
        $offering = CourseOffering::where('course_id', $course->id)->first();
        $this->offeringId = $offering->id;

        // Schedule rule (Sunday)
        $ruleId = Str::uuid()->toString();
        $rule = ScheduleRule::firstOrCreate(
            ['offering_id' => $offering->id, 'weekday' => 'sun'],
            [
                'id'             => $ruleId,
                'type'           => 'lecture',
                'instructor_id'  => $this->ownerId,
                'room_id'        => $room->id,
                'start_time'     => '09:00',
                'end_time'       => '11:00',
                'academic_levels'=> [1, 2, 3],
            ]
        );

        // Students
        $this->studentId = Str::uuid()->toString();
        Student::firstOrCreate(['university_id' => '20240001'], [
            'id'               => $this->studentId,
            'name'             => 'أحمد محمود',
            'academic_level'   => 2,
            'department_id'    => $dept->id,
            'enrollment_status'=> 'active',
        ]);
        $st = Student::where('university_id', '20240001')->first();
        $this->studentId = $st->id;

        $this->studentId2 = Str::uuid()->toString();
        Student::firstOrCreate(['university_id' => '20240002'], [
            'id'               => $this->studentId2,
            'name'             => 'فاطمة علي',
            'academic_level'   => 2,
            'department_id'    => $dept->id,
            'enrollment_status'=> 'active',
        ]);
        $st2 = Student::where('university_id', '20240002')->first();
        $this->studentId2 = $st2->id;

        // Student with wrong code (not found)
        Student::firstOrCreate(['university_id' => '20249999'], [
            'id'               => Str::uuid()->toString(),
            'name'             => 'طالب آخر',
            'academic_level'   => 4, // wrong level → NOT_ELIGIBLE
            'enrollment_status'=> 'active',
        ]);

        // Inactive student
        Student::firstOrCreate(['university_id' => '20248888'], [
            'id'               => Str::uuid()->toString(),
            'name'             => 'موقوف',
            'academic_level'   => 2,
            'department_id'    => $dept->id,
            'enrollment_status'=> 'suspended',
        ]);

        // Enrollments
        OfferingEnrollment::firstOrCreate(
            ['offering_id' => $offering->id, 'student_id' => $st->id],
            ['id' => Str::uuid()->toString(), 'status' => 'confirmed', 'source' => 'auto']
        );
        OfferingEnrollment::firstOrCreate(
            ['offering_id' => $offering->id, 'student_id' => $st2->id],
            ['id' => Str::uuid()->toString(), 'status' => 'confirmed', 'source' => 'auto']
        );

        // Session (Sunday 2026-09-20)
        $sessionId = Str::uuid()->toString();
        ClassSession::firstOrCreate(
            ['schedule_id' => $rule->id, 'date' => '2026-09-20'],
            ['id' => $sessionId, 'status' => 'scheduled']
        );
        $sess = ClassSession::where('date', '2026-09-20')->first();
        $this->sessionId = $sess->id;

        // Reset session to scheduled so we can open it
        $sess->update(['status' => 'scheduled', 'opened_at' => null, 'closed_at' => null]);

        // Record for student2 (will become absent after close)
        $rec = AttendanceRecord::firstOrCreate(
            ['session_id' => $sess->id, 'student_id' => $st2->id],
            ['id' => Str::uuid()->toString(), 'status' => 'pending']
        );
        $this->recordId = $rec->id;

        DB::statement('PRAGMA foreign_keys = ON');
    }

    // ── Scenario helpers ─────────────────────────────────────────────────────

    private function scheduleImportDryRun(): array
    {
        // Build a minimal XLSX in memory using OpenSpout, then call the import endpoint
        $tmpFile = storage_path('app/tmp_schedule_dry_run.xlsx');
        $writer = new \OpenSpout\Writer\XLSX\Writer();
        $writer->openToFile($tmpFile);
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([
            'المادة', 'كود المادة', 'النوع', 'الفرقة', 'التخصص', 'اليوم', 'من', 'إلى', 'القاعة',
        ]));
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([
            'خوارزميات', 'CS201', 'محاضرة', '2', 'حاسبات', 'الأحد', '11:00', '13:00', 'مدرج 2',
        ]));
        $writer->close();

        $file = new \Illuminate\Http\UploadedFile($tmpFile, 'schedule.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $request = HttpRequest::create(
            $this->baseUrl . '/api/schedule/import',
            'POST',
        );
        $request->headers->set('X-Device-Token', $this->token);
        $request->headers->set('Accept', 'application/json');
        $request->request->set('dry_run', '1');
        $request->files->set('file', $file);

        $response = app()->handle($request);
        @unlink($tmpFile);

        return [
            'request'  => ['method' => 'POST', 'url' => '/api/schedule/import', 'body' => ['dry_run' => 1, 'file' => 'schedule.xlsx']],
            'response' => ['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)],
        ];
    }

    private function scheduleImportErrors(): array
    {
        // Missing required column "الفرقة"
        $tmpFile = storage_path('app/tmp_schedule_errors.xlsx');
        $writer = new \OpenSpout\Writer\XLSX\Writer();
        $writer->openToFile($tmpFile);
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([
            'المادة', 'النوع', 'اليوم', 'من', 'إلى', 'القاعة',
        ]));
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([
            '', 'محاضرة', 'الأحد', 'وقت_خاطئ', '13:00', 'قاعة أ',
        ]));
        $writer->close();

        $file = new \Illuminate\Http\UploadedFile($tmpFile, 'schedule_bad.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $request = HttpRequest::create($this->baseUrl . '/api/schedule/import', 'POST');
        $request->headers->set('X-Device-Token', $this->token);
        $request->headers->set('Accept', 'application/json');
        $request->files->set('file', $file);

        $response = app()->handle($request);
        @unlink($tmpFile);

        return [
            'request'  => ['method' => 'POST', 'url' => '/api/schedule/import', 'body' => ['file' => 'schedule_bad.xlsx']],
            'response' => ['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)],
        ];
    }

    private function scheduleImportSuccess(): array
    {
        $tmpFile = storage_path('app/tmp_schedule_ok.xlsx');
        $writer = new \OpenSpout\Writer\XLSX\Writer();
        $writer->openToFile($tmpFile);
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([
            'المادة', 'كود المادة', 'النوع', 'الفرقة', 'التخصص', 'اليوم', 'من', 'إلى', 'القاعة',
        ]));
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([
            'تراكيب بيانات', 'CS202', 'محاضرة', '2', 'حاسبات', 'الاثنين', '09:00', '11:00', 'مدرج 2',
        ]));
        $writer->close();

        $file = new \Illuminate\Http\UploadedFile($tmpFile, 'schedule_ok.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $request = HttpRequest::create($this->baseUrl . '/api/schedule/import', 'POST');
        $request->headers->set('X-Device-Token', $this->token);
        $request->headers->set('Accept', 'application/json');
        $request->files->set('file', $file);

        $response = app()->handle($request);
        @unlink($tmpFile);

        return [
            'request'  => ['method' => 'POST', 'url' => '/api/schedule/import', 'body' => ['file' => 'schedule_ok.xlsx']],
            'response' => ['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)],
        ];
    }

    private function studentsImport(): array
    {
        $tmpFile = storage_path('app/tmp_students.xlsx');
        $writer = new \OpenSpout\Writer\XLSX\Writer();
        $writer->openToFile($tmpFile);
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([
            'الاسم', 'الكود الجامعي', 'الفرقة', 'التخصص',
        ]));
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([
            'نور الهدى محمد', '20240010', '2', 'حاسبات',
        ]));
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([
            'سارة أحمد', '20240011', '2', 'حاسبات',
        ]));
        $writer->close();

        $file = new \Illuminate\Http\UploadedFile($tmpFile, 'students.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $request = HttpRequest::create($this->baseUrl . '/api/students/import', 'POST');
        $request->headers->set('X-Device-Token', $this->token);
        $request->headers->set('Accept', 'application/json');
        $request->files->set('file', $file);

        $response = app()->handle($request);
        @unlink($tmpFile);

        return [
            'request'  => ['method' => 'POST', 'url' => '/api/students/import', 'body' => ['file' => 'students.xlsx']],
            'response' => ['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)],
        ];
    }
}
