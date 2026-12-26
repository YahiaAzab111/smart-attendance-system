<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CourseOfferingResource;
use App\Models\CourseOffering;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CourseOfferingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = CourseOffering::with(['course.department', 'term'])
            ->withCount(['enrollments', 'scheduleRules']);

        if ($request->filled('term_id')) {
            $query->where('term_id', $request->query('term_id'));
        }

        $offerings = $query->latest()->get();

        return response()->json([
            'data' => CourseOfferingResource::collection($offerings),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'course_id' => [
                'required',
                Rule::exists('courses', 'id')->whereNull('deleted_at'),
            ],
            'term_id' => [
                'required',
                Rule::exists('terms_academic', 'id')->whereNull('deleted_at'),
                Rule::unique('offerings_course')->where(function ($query) use ($request) {
                    return $query->where('course_id', $request->input('course_id'))
                                 ->whereNull('deleted_at');
                }),
            ],
        ]);

        $offering = CourseOffering::create([
            'id' => Str::uuid()->toString(),
            'course_id' => $validated['course_id'],
            'term_id' => $validated['term_id'],
        ]);

        $offering->load(['course.department', 'term']);

        return response()->json([
            'message' => __('app.offering_created'),
            'data' => new CourseOfferingResource($offering),
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        $offering = CourseOffering::with(['course.department', 'term'])
            ->withCount(['enrollments', 'scheduleRules'])
            ->findOrFail($id);

        return response()->json([
            'data' => new CourseOfferingResource($offering),
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $offering = CourseOffering::findOrFail($id);
        $offering->delete();

        return response()->json([
            'message' => __('app.offering_deleted'),
        ]);
    }
}
