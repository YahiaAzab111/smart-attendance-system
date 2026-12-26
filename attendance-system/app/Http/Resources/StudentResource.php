<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'university_id' => $this->university_id,
            'name' => $this->name,
            'email' => $this->email,
            'photo_url' => $this->photo_url,
            'department_id' => $this->department_id,
            'department' => new DepartmentResource($this->whenLoaded('department')),
            'academic_level' => (int) $this->academic_level,
            'enrollment_status' => $this->enrollment_status,
            'active_card' => new CardStudentResource($this->whenLoaded('activeCard')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
