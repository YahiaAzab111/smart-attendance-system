<?php

namespace App\Services;

use App\Models\AcademicTerm;
use App\Models\ClassSession;
use App\Models\Holiday;
use App\Models\ScheduleRule;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class SessionGeneratorService
{
    /**
     * Map Carbon dayOfWeek (0 = Sunday ... 6 = Saturday) to schema weekday codes.
     */
    public static function getWeekdayCode(Carbon $date): string
    {
        $map = [
            0 => 'sun', 1 => 'mon', 2 => 'tue',
            3 => 'wed', 4 => 'thu', 5 => 'fri', 6 => 'sat',
        ];
        return $map[$date->dayOfWeek];
    }

    /**
     * Generate missing sessions for a given date for the current/matching term.
     * Lazy and idempotent: creates missing sessions of the owner for that date
     * from slots of the term containing the date, only on the right weekday,
     * only between start/end dates, and NEVER on a holiday.
     *
     * @return Collection<int, ClassSession>
     */
    public function generateForDate(string $date): Collection
    {
        $carbon = Carbon::parse($date);
        $dateStr = $carbon->toDateString();
        $weekday = self::getWeekdayCode($carbon);

        // Check if date falls in a holiday
        if (Holiday::isHoliday($dateStr)) {
            // Cancel any previously scheduled session on this holiday (audited,
            // so deleting the holiday can restore it to 'scheduled')
            $holidayId = Holiday::where('from_date', '<=', $dateStr)
                ->where('to_date', '>=', $dateStr)
                ->value('id');
            $actor = User::first();

            ClassSession::where('date', $dateStr)
                ->where('status', 'scheduled')
                ->get()
                ->each(function (ClassSession $session) use ($holidayId, $actor) {
                    $session->update(['status' => 'cancelled']);
                    if ($actor) {
                        \App\Models\AuditLog::create([
                            'id' => Str::uuid()->toString(),
                            'user_id' => $actor->id,
                            'action' => 'cancel_session_by_holiday',
                            'entity_type' => 'ClassSession',
                            'entity_id' => $session->id,
                            'old_value' => ['status' => 'scheduled'],
                            'new_value' => ['status' => 'cancelled', 'holiday_id' => $holidayId],
                        ]);
                    }
                });

            return ClassSession::with(['schedule.offering.course', 'schedule.room', 'schedule.departments'])
                ->where('date', $dateStr)
                ->whereHas('schedule', fn($q) => $q->whereNull('deleted_at'))
                ->get();
        }

        // Find active term containing this date
        $term = AcademicTerm::where('start_date', '<=', $dateStr)
            ->where('end_date', '>=', $dateStr)
            ->where('is_current', 1)
            ->first();

        if (!$term) {
            // Also check non-current terms for past viewing if any
            $term = AcademicTerm::where('start_date', '<=', $dateStr)
                ->where('end_date', '>=', $dateStr)
                ->first();
        }

        if (!$term) {
            return collect();
        }

        $owner = User::first();
        if (!$owner) {
            return collect();
        }

        $slots = ScheduleRule::where('weekday', $weekday)
            ->where('instructor_id', $owner->id)
            ->whereHas('offering', fn($q) => $q->where('term_id', $term->id))
            ->whereNull('deleted_at')
            ->get();

        foreach ($slots as $slot) {
            $exists = ClassSession::where('schedule_id', $slot->id)
                ->where('date', $dateStr)
                ->exists();

            if (!$exists) {
                try {
                    ClassSession::create([
                        'id' => Str::uuid()->toString(),
                        'schedule_id' => $slot->id,
                        'date' => $dateStr,
                        'status' => 'scheduled',
                    ]);
                } catch (\Throwable $e) {
                    // Ignore duplicate key collision
                }
            }
        }

        return ClassSession::with(['schedule.offering.course', 'schedule.room', 'schedule.departments'])
            ->where('date', $dateStr)
            ->whereHas('schedule', fn($q) => $q->whereNull('deleted_at'))
            ->orderBy('created_at')
            ->get();
    }
}
