<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ClassSession;
use App\Models\CourseOffering;
use App\Models\OfferingEnrollment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Support\ExcelExport;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportController extends Controller
{
    /**
     * GET /api/courses/{offering}/report
     * Attendance report per student with counts and percentage.
     */
    public function courseReport(string $offeringId): JsonResponse
    {
        $offering = CourseOffering::with(['course', 'term'])->findOrFail($offeringId);

        // Get total valid sessions for this offering (exclude empty closed sessions with no attendance records)
        $totalSessions = ClassSession::whereHas('schedule', function ($q) use ($offeringId) {
            $q->where('offering_id', $offeringId);
        })
            ->where('status', 'closed')
            ->whereHas('attendanceRecords')
            ->count();

        // Query students enrolled
        $enrollments = OfferingEnrollment::with('student.department')
            ->where('offering_id', $offeringId)
            ->where('status', 'confirmed')
            ->get();

        // عدّادات كل الطلاب باستعلام مجمّع واحد بدل استعلام لكل طالب (N+1)
        $countsByStudent = DB::table('records_attendance as ra')
            ->join('sessions_class as sc', 'sc.id', '=', 'ra.session_id')
            ->join('rules_schedule as rs', 'rs.id', '=', 'sc.schedule_id')
            ->where('rs.offering_id', $offeringId)
            ->where('sc.status', 'closed')
            ->whereNull('ra.deleted_at')
            ->whereNull('sc.deleted_at')
            ->whereNull('rs.deleted_at')
            ->groupBy('ra.student_id')
            ->selectRaw("
                ra.student_id,
                SUM(CASE WHEN ra.status = 'present' THEN 1 ELSE 0 END) as present_cnt,
                SUM(CASE WHEN ra.status = 'late' THEN 1 ELSE 0 END) as late_cnt,
                SUM(CASE WHEN ra.status = 'absent' THEN 1 ELSE 0 END) as absent_cnt
            ")
            ->get()
            ->keyBy('student_id');

        $studentsReport = [];
        $below75Count = 0;
        $totalPercentages = 0;

        foreach ($enrollments as $en) {
            $st = $en->student;
            if (!$st) continue;

            $records = $countsByStudent->get($st->id);
            $present = (int)($records->present_cnt ?? 0);
            $late = (int)($records->late_cnt ?? 0);
            $absent = (int)($records->absent_cnt ?? 0);

            // Present + late count towards attendance
            $effectiveAttended = $present + $late;
            $percentage = $totalSessions > 0 ? round(($effectiveAttended / $totalSessions) * 100, 1) : 0.0;

            if ($percentage < 75.0) {
                $below75Count++;
            }
            $totalPercentages += $percentage;

            $studentsReport[] = [
                'student_id' => $st->id,
                'university_id' => $st->university_id,
                'name' => $st->name,
                'academic_level' => $st->academic_level,
                'specialization' => $st->department?->name ?? 'عام',
                'present_count' => $present,
                'late_count' => $late,
                'absent_count' => $absent,
                'attendance_percentage' => $percentage,
            ];
        }

        $studentCount = count($studentsReport);
        $averageAttendance = $studentCount > 0 ? round($totalPercentages / $studentCount, 1) : 0.0;

        return response()->json([
            'course' => [
                'code' => $offering->course?->code,
                'name' => $offering->course?->name,
                'term' => $offering->term?->term_name,
            ],
            'summary' => [
                'total_sessions' => $totalSessions,
                'students_count' => $studentCount,
                'average_attendance' => $averageAttendance,
                'below_75_count' => $below75Count,
            ],
            'data' => $studentsReport,
        ]);
    }

    /**
     * GET /api/courses/{offering}/report/export (XLSX)
     */
    public function exportCourseReport(string $offeringId): BinaryFileResponse
    {
        $response = $this->courseReport($offeringId);
        $data = $response->getData(true);

        $tempPath = storage_path('app/report_' . $offeringId . '_' . time() . '.xlsx');

        $headers = ['الكود الجامعي', 'اسم الطالب', 'الفرقة', 'التخصص', 'حاضر', 'متأخر', 'غائب', 'نسبة الحضور (%)'];

        $rows = [];
        foreach ($data['data'] as $row) {
            $rows[] = [
                $row['university_id'],
                $row['name'],
                $row['academic_level'],
                $row['specialization'],
                $row['present_count'],
                $row['late_count'],
                $row['absent_count'],
                $row['attendance_percentage'] . '%',
            ];
        }

        ExcelExport::write($tempPath, $headers, $rows);

        $cName = preg_replace('/[\\\\\\/:*?"<>|]+/u', '-', $data['course']['name'] ?? 'مادة');
        $fileName = 'تقرير-حضور-' . trim($cName) . '-' . now()->format('Y-m-d') . '.xlsx';

        return response()->download($tempPath, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /**
     * GET /api/audit-logs
     */
    public function auditLogs(Request $request): JsonResponse
    {
        $perPage = min((int)$request->query('per_page', 25), 100);
        $logs = AuditLog::with('user')
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        return response()->json($logs);
    }
}
