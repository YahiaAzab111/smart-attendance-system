<?php

namespace App\Http\Resources;

use App\Support\ArabicHelper;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ScheduleRuleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'offering_id' => $this->offering_id,
            'type' => $this->type,
            'type_label' => match ($this->type) {
                'lecture' => 'محاضرة',
                'section' => 'سكشن',
                'lab' => 'معمل',
                default => $this->type,
            },
            'instructor_id' => $this->instructor_id,
            'department_id' => $this->department_id,
            'room_id' => $this->room_id,
            'weekday' => $this->weekday,
            'weekday_label' => ArabicHelper::weekdayLabel($this->weekday),
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'offering' => new CourseOfferingResource($this->whenLoaded('offering')),
            'instructor' => new UserResource($this->whenLoaded('instructor')),
            'department' => new DepartmentResource($this->whenLoaded('department')),
            'room' => new RoomResource($this->whenLoaded('room')),
        ];
    }
}
