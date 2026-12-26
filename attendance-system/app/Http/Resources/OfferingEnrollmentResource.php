<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OfferingEnrollmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'student_id' => $this->student_id,
            'offering_id' => $this->offering_id,
            'status' => $this->status,
            'created_at' => $this->created_at?->toIso8601String(),
            'student' => new StudentResource($this->whenLoaded('student')),
        ];
    }
}
