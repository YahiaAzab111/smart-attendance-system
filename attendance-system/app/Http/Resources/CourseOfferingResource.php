<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CourseOfferingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'course_id' => $this->course_id,
            'term_id' => $this->term_id,
            'course' => new CourseResource($this->whenLoaded('course')),
            'term' => new AcademicTermResource($this->whenLoaded('term')),
            'enrollments_count' => $this->whenCounted('enrollments'),
            'schedules_count' => $this->whenCounted('scheduleRules'),
        ];
    }
}
