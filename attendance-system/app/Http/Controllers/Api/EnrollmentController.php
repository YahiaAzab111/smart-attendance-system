<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OfferingEnrollment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EnrollmentController extends Controller
{
    /**
     * PATCH /api/enrollments/{id}
     * Update enrollment status: confirmed | removed.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $enrollment = OfferingEnrollment::findOrFail($id);

        $validated = $request->validate([
            'status' => 'required|in:confirmed,removed',
        ]);

        $enrollment->update([
            'status' => $validated['status'],
        ]);

        return response()->json([
            'message' => __('app.enrollment_updated'),
            'data' => $enrollment->fresh()->load('student.department'),
        ]);
    }
}
