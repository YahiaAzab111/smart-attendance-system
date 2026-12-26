<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClassSessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $records = $this->attendanceRecords;

        $counters = [
            'total' => $records ? $records->count() : 0,
            'present' => $records ? $records->where('status', 'present')->count() : 0,
            'late' => $records ? $records->where('status', 'late')->count() : 0,
            'absent' => $records ? $records->where('status', 'absent')->count() : 0,
            'pending' => $records ? $records->where('status', 'pending')->count() : 0,
        ];

        return [
            'id' => $this->id,
            'schedule_id' => $this->schedule_id,
            'date' => $this->date,
            'status' => $this->status,
            'opened_at' => $this->opened_at?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'late_after_minutes' => (int) $this->late_after_minutes,
            'counters' => $counters,
            'schedule' => new ScheduleRuleResource($this->whenLoaded('schedule')),
        ];
    }
}
