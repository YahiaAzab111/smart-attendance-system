<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicTerm;
use App\Models\ClassSession;
use App\Models\Holiday;
use App\Models\ScheduleRule;
use App\Models\User;
use App\Services\SessionGeneratorService;
use App\Support\ArabicHelper;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MyController extends Controller
{
    public function __construct(
        protected SessionGeneratorService $generator
    ) {}

    /**
     * GET /api/today
     * Lazy generation of today's sessions, returns today's sessions list.
     */
    public function today(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => 'nullable|date_format:Y-m-d',
        ]);

        $date = $validated['date'] ?? now()->toDateString();
        $sessions = $this->generator->generateForDate($date);
        // عدّادات الجلسة المفتوحة مع نفس الرد، فالداشبورد ما يحتاجش طلب تاني
        if ($sessions->isNotEmpty()) {
            $sessions->loadCount([
                'attendanceRecords as counters_total',
                'attendanceRecords as counters_present' => fn($q) => $q->where('status', 'present'),
                'attendanceRecords as counters_late' => fn($q) => $q->where('status', 'late'),
                'attendanceRecords as counters_pending' => fn($q) => $q->where('status', 'pending'),
                'attendanceRecords as counters_absent' => fn($q) => $q->where('status', 'absent'),
            ]);
            $sessions->each(function ($session) {
                $session->setAttribute('counters', [
                    'total' => (int)$session->counters_total,
                    'present' => (int)$session->counters_present,
                    'late' => (int)$session->counters_late,
                    'pending' => (int)$session->counters_pending,
                    'absent' => (int)$session->counters_absent,
                ]);
            });
        }

        $carbon = Carbon::parse($date);
        $weekdayCode = SessionGeneratorService::getWeekdayCode($carbon);

        return response()->json([
            'date' => $date,
            'weekday' => $weekdayCode,
            'weekday_arabic' => ArabicHelper::weekdayLabel($weekdayCode),
            'is_holiday' => Holiday::isHoliday($date),
            'sessions' => $sessions,
        ]);
    }

    /**
     * GET /api/week
     * Returns weekly schedule Saturday -> Friday with holidays flagged.
     */
    public function week(Request $request): JsonResponse
    {
        $owner = User::first();
        if (!$owner) {
            return response()->json(['days' => []]);
        }

        // Default to current week's Saturday
        $validated = $request->validate([
            'start' => 'nullable|date_format:Y-m-d',
        ]);
        $startInput = $validated['start'] ?? null;
        if ($startInput) {
            $start = Carbon::parse($startInput)->startOfDay();
        } else {
            $now = now();
            // In Carbon, Saturday is day 6.
            $start = $now->copy();
            if ($now->dayOfWeek !== Carbon::SATURDAY) {
                $start = $now->copy()->previous(Carbon::SATURDAY);
            }
            $start = $start->startOfDay();
        }

        $term = AcademicTerm::current();

        // استعلام واحد لمواعيد الأسبوع كله + واحد للإجازات، بدل 14 استعلام
        // (7 أيام × مواعيد وإجازة) على سيرفر محلي أحادي الخيط.
        $weekEnd = $start->copy()->addDays(6);
        $allSlots = ScheduleRule::with(['offering.course', 'room', 'departments'])
            ->where('instructor_id', $owner->id)
            ->whereHas('offering', function ($q) use ($term) {
                if ($term) {
                    $q->where('term_id', $term->id);
                }
            })
            ->whereNull('deleted_at')
            ->orderBy('start_time')
            ->get()
            ->groupBy('weekday');
        $holidays = Holiday::where('from_date', '<=', $weekEnd->toDateString())
            ->where('to_date', '>=', $start->toDateString())
            ->get();

        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $currentDate = $start->copy()->addDays($i);
            $dateStr = $currentDate->toDateString();
            $weekdayCode = SessionGeneratorService::getWeekdayCode($currentDate);

            $days[] = [
                'date' => $dateStr,
                'weekday' => $weekdayCode,
                'weekday_arabic' => ArabicHelper::weekdayLabel($weekdayCode),
                'is_holiday' => $holidays->contains(
                    fn($h) => $h->from_date <= $dateStr && $h->to_date >= $dateStr
                ),
                'slots' => $allSlots->get($weekdayCode, collect())->values(),
            ];
        }

        return response()->json([
            'week_start' => $start->toDateString(),
            'week_end' => $start->copy()->addDays(6)->toDateString(),
            'days' => $days,
        ]);
    }
}
