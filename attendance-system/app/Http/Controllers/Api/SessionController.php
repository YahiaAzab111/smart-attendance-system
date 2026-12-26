<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\ClassSession;
use App\Models\Student;
use App\Services\AttendanceService;
use App\Support\ArabicHelper;
use App\Support\ExcelExport;
use App\Support\SqliteUdfRegistrar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SessionController extends Controller
{
    public function __construct(
        protected AttendanceService $attendanceService
    ) {}

    /**
     * GET /api/sessions?course_id=&page=&per_page=
     */
    public function index(Request $request): JsonResponse
    {
        // العدّادات بتيجي مع القائمة نفسها (استعلام واحد) بدل ما الفرونت
        // يطلب كل جلسة لوحدها — php -S أحادي الخيط وكل طلب بيقف في الطابور.
        $query = ClassSession::with(['schedule.offering.course', 'schedule.room'])
            ->withCount([
                'attendanceRecords as counters_total',
                'attendanceRecords as counters_present' => fn($q) => $q->where('status', 'present'),
                'attendanceRecords as counters_late' => fn($q) => $q->where('status', 'late'),
                'attendanceRecords as counters_pending' => fn($q) => $q->where('status', 'pending'),
                'attendanceRecords as counters_absent' => fn($q) => $q->where('status', 'absent'),
            ])
            ->whereHas('schedule', fn($q) => $q->whereNull('deleted_at'))
            ->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc');

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('course_id')) {
            $query->whereHas('schedule.offering', function ($q) use ($request) {
                $q->where('course_id', $request->query('course_id'));
            });
        }

        $perPage = min((int)$request->query('per_page', 15), 100);
        $sessions = $query->paginate($perPage);
        $sessions->getCollection()->each(function ($session) {
            $session->setAttribute('counters', [
                'total' => (int)$session->counters_total,
                'present' => (int)$session->counters_present,
                'late' => (int)$session->counters_late,
                'pending' => (int)$session->counters_pending,
                'absent' => (int)$session->counters_absent,
            ]);
        });

        return response()->json($sessions);
    }

    /**
     * GET /api/sessions/{id}
     */
    public function show(string $id): JsonResponse
    {
        $session = ClassSession::with(['schedule.offering.course', 'schedule.room', 'schedule.departments'])
            ->findOrFail($id);

        $counts = AttendanceRecord::where('session_id', $session->id)
            ->selectRaw("
                COUNT(*) as total,
                SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) as present_count,
                SUM(CASE WHEN status = 'late' THEN 1 ELSE 0 END) as late_count,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_count,
                SUM(CASE WHEN status = 'absent' THEN 1 ELSE 0 END) as absent_count
            ")->first();

        return response()->json([
            'session' => $session,
            'counters' => [
                'total' => (int)$counts->total,
                'present' => (int)$counts->present_count,
                'late' => (int)$counts->late_count,
                'pending' => (int)$counts->pending_count,
                'absent' => (int)$counts->absent_count,
            ],
        ]);
    }

    /**
     * POST /api/sessions/{id}/open
     */
    public function open(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'late_after_minutes' => 'nullable|integer|min:0|max:600',
        ]);

        $session = ClassSession::findOrFail($id);
        $lateAfter = (int)($data['late_after_minutes'] ?? 15);

        $opened = $this->attendanceService->openSession($session, $lateAfter);

        return response()->json([
            'message' => __('app.session_opened'),
            'session' => $opened,
        ]);
    }

    /**
     * POST /api/sessions/{id}/scan
     */
    public function scan(Request $request, string $id): JsonResponse
    {
        $session = ClassSession::findOrFail($id);

        $request->validate([
            'code' => 'required|string',
        ]);

        $result = $this->attendanceService->scan($session, $request->input('code'));

        return response()->json($result);
    }

    /**
     * POST /api/sessions/{id}/close
     */
    public function close(string $id): JsonResponse
    {
        $session = ClassSession::findOrFail($id);
        $closed = $this->attendanceService->closeSession($session);

        return response()->json([
            'message' => __('app.session_closed'),
            'session' => $closed,
        ]);
    }

    /**
     * GET /api/sessions/{id}/recent-scans
     */
    public function recentScans(string $id): JsonResponse
    {
        $scans = AttendanceRecord::with('student.department')
            ->where('session_id', $id)
            ->whereIn('status', ['present', 'late'])
            ->orderBy('scanned_at', 'desc')
            ->limit(20)
            ->get();

        return response()->json(['data' => $scans]);
    }

    /**
     * GET /api/sessions/{id}/records?status=&search=&page=
     */
    public function records(Request $request, string $id): JsonResponse
    {
        $query = AttendanceRecord::with('student.department')
            ->where('session_id', $id);

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('search')) {
            $s = trim((string)$request->query('search'));
            $normName = ArabicHelper::normalizeSearch($s);
            $normCode = ArabicHelper::normalizeUniversityId($s);

            if ($normName !== '' || $normCode !== '') {
                $connection = DB::connection();

                if (SqliteUdfRegistrar::supports($connection)) {
                    $query->whereHas('student', function ($sq) use ($normName, $normCode) {
                        $sq->where(function ($sub) use ($normName, $normCode) {
                            if ($normName !== '') {
                                $sub->orWhereRaw('INSTR(norm_ar_search(name), ?) > 0', [$normName]);
                            }
                            if ($normCode !== '') {
                                $sub->orWhereRaw('INSTR(norm_univ_id(university_id), ?) > 0', [$normCode]);
                            }
                        });
                    });
                } else {
                    $statusFilter = $request->filled('status') ? $request->query('status') : null;
                    $matchingIds = Student::select(['id', 'name', 'university_id'])
                        ->whereHas('attendanceRecords', function ($rq) use ($id, $statusFilter) {
                            $rq->where('session_id', $id);
                            if ($statusFilter !== null) {
                                $rq->where('status', $statusFilter);
                            }
                        })
                        ->get()
                        ->filter(function (Student $st) use ($normName, $normCode) {
                            $nameMatch = $normName !== '' && str_contains(ArabicHelper::normalizeSearch($st->name), $normName);
                            $codeMatch = $normCode !== '' && str_contains(ArabicHelper::normalizeUniversityId($st->university_id), $normCode);
                            return $nameMatch || $codeMatch;
                        })
                        ->pluck('id');

                    $query->whereIn('student_id', $matchingIds);
                }
            }
        }

        $perPage = min((int)$request->query('per_page', 50), 100);
        $records = $query->orderBy('status')->paginate($perPage);

        return response()->json($records);
    }

    /**
     * PATCH /api/records/{id}
     */
    public function updateRecord(Request $request, string $id): JsonResponse
    {
        $record = AttendanceRecord::findOrFail($id);

        $data = $request->validate([
            'status' => 'required|in:present,late,absent',
            'excuse_note' => 'nullable|string|max:500',
        ]);

        $updated = $this->attendanceService->updateRecord($record, $data);

        return response()->json([
            'message' => __('app.record_updated'),
            'data' => $updated->load('student.department'),
        ]);
    }

    /**
     * GET /api/sessions/{id}/export (XLSX, Arabic headers, RTL)
     */
    public function export(string $id): BinaryFileResponse
    {
        $session = ClassSession::with(['schedule.offering.course'])->findOrFail($id);

        $records = AttendanceRecord::with('student.department')
            ->where('session_id', $session->id)
            ->orderBy('status')
            ->get();

        $tempPath = storage_path('app/session_' . $session->id . '_' . time() . '.xlsx');

        $headers = ['الكود الجامعي', 'اسم الطالب', 'الفرقة', 'التخصص', 'حالة الحضور', 'وقت المسح', 'طريقة التسجيل', 'ملاحظات العذر'];

        $statusLabels = [
            'present' => 'حاضر',
            'late' => 'متأخر',
            'absent' => 'غائب',
            'pending' => 'معلق',
        ];

        $rows = [];
        foreach ($records as $r) {
            $rows[] = [
                $r->student?->university_id,
                $r->student?->name,
                $r->student?->academic_level,
                $r->student?->department?->name ?? 'عام',
                $statusLabels[$r->status] ?? $r->status,
                $r->scanned_at ? $r->scanned_at->format('g:i:s') . ' ' . ($r->scanned_at->hour < 12 ? 'ص' : 'م') : '',
                $r->method === 'qr' ? 'مسح QR' : ($r->method === 'manual' ? 'يدوي' : ''),
                $r->excuse_note ?? '',
            ];
        }

        ExcelExport::write($tempPath, $headers, $rows);

        $courseName = preg_replace('/[\\\\\\/:*?"<>|]+/u', '-', $session->schedule?->offering?->course?->name ?? 'جلسة');
        $fileName = 'كشف-حضور-' . trim($courseName) . '-' . $session->date . '.xlsx';

        return response()->download($tempPath, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
}
