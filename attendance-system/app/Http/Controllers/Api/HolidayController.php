<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ClassSession;
use App\Models\Holiday;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class HolidayController extends Controller
{
    /**
     * GET /api/holidays
     */
    public function index(): JsonResponse
    {
        $holidays = Holiday::orderBy('from_date')->get();
        return response()->json(['data' => $holidays]);
    }

    /**
     * POST /api/holidays
     * When a holiday is created over an existing 'scheduled' session, set it to 'cancelled'
     * (with an audit entry, so deleting the holiday can later restore exactly those).
     * Open/closed sessions are never touched.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from_date' => 'required|date_format:Y-m-d',
            'to_date' => 'required|date_format:Y-m-d|after_or_equal:from_date',
            'reason' => 'nullable|string|max:255',
        ]);

        $holiday = DB::transaction(function () use ($data) {
            $h = Holiday::create([
                'id' => Str::uuid()->toString(),
                'from_date' => $data['from_date'],
                'to_date' => $data['to_date'],
                'reason' => $data['reason'] ?? null,
            ]);

            // Cancel any scheduled sessions falling within this holiday range
            $sessions = ClassSession::where('status', 'scheduled')
                ->where('date', '>=', $data['from_date'])
                ->where('date', '<=', $data['to_date'])
                ->get();

            foreach ($sessions as $session) {
                $session->update(['status' => 'cancelled']);
                $this->auditSessionTransition($session, 'cancel_session_by_holiday', 'scheduled', 'cancelled', $h->id);
            }

            return $h;
        });

        return response()->json([
            'message' => __('app.holiday_created'),
            'data' => $holiday,
        ], 201);
    }

    /**
     * DELETE /api/holidays/{id}
     * Sessions this holiday cancelled go back to 'scheduled', provided they were
     * never opened/closed, no other holiday still covers their date, and they
     * were not cancelled manually (manual cancellation writes a 'cancel_session'
     * audit entry and must stay cancelled). Open/closed sessions are untouched.
     */
    public function destroy(string $id): JsonResponse
    {
        $holiday = Holiday::findOrFail($id);

        DB::transaction(function () use ($holiday) {
            $from = $holiday->from_date;
            $to = $holiday->to_date;
            $holidayId = $holiday->id;
            $holiday->delete();

            $candidates = ClassSession::where('status', 'cancelled')
                ->where('date', '>=', $from)
                ->where('date', '<=', $to)
                ->whereNull('opened_at')
                ->whereNull('closed_at')
                ->get();

            if ($candidates->isEmpty()) {
                return;
            }

            // Sessions cancelled manually (not by a holiday) stay cancelled.
            $manuallyCancelledIds = AuditLog::where('entity_type', 'ClassSession')
                ->where('action', 'cancel_session')
                ->whereIn('entity_id', $candidates->pluck('id'))
                ->pluck('entity_id')
                ->flip();

            foreach ($candidates as $session) {
                if (isset($manuallyCancelledIds[$session->id])) {
                    continue;
                }
                // Another holiday still covering this date keeps it cancelled;
                // deleting that last holiday will restore it then.
                if (Holiday::isHoliday($session->date)) {
                    continue;
                }

                $session->update(['status' => 'scheduled']);
                $this->auditSessionTransition($session, 'restore_session_after_holiday', 'cancelled', 'scheduled', $holidayId);
            }
        });

        return response()->json(['message' => __('app.holiday_deleted')]);
    }

    private function auditSessionTransition(ClassSession $session, string $action, string $oldStatus, string $newStatus, string $holidayId): void
    {
        $actor = User::first();
        if (!$actor) {
            return; // audit user_id is NOT NULL; no owner yet = nothing to attribute
        }

        AuditLog::create([
            'id' => Str::uuid()->toString(),
            'user_id' => $actor->id,
            'action' => $action,
            'entity_type' => 'ClassSession',
            'entity_id' => $session->id,
            'old_value' => ['status' => $oldStatus],
            'new_value' => ['status' => $newStatus, 'holiday_id' => $holidayId],
        ]);
    }
}
