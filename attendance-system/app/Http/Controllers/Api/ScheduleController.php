<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicTerm;
use App\Models\ClassSession;
use App\Models\ScheduleRule;
use App\Services\AttendanceService;
use App\Services\RosterImportService;
use App\Services\ScheduleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ScheduleController extends Controller
{
    public function __construct(
        private ScheduleService     $scheduleService,
        private RosterImportService $importService,
        private AttendanceService   $attendanceService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = ScheduleRule::with(['offering.course', 'offering.term', 'room', 'instructor', 'departments'])
            ->orderBy('weekday')->orderBy('start_time');

        if ($request->filled('offering_id')) {
            $query->where('offering_id', $request->query('offering_id'));
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'offering_id'      => ['nullable', Rule::exists('offerings_course', 'id')->whereNull('deleted_at')],
            'course_name'      => 'nullable|required_without:offering_id|string|max:255',
            'course_code'      => 'nullable|string|max:50',
            'type'             => 'required|in:lecture,section,lab',
            'room_id'          => ['nullable', Rule::exists('rooms', 'id')->whereNull('deleted_at')],
            'room_name'        => 'nullable|required_without:room_id|string|max:255',
            'weekday'          => 'required|in:sat,sun,mon,tue,wed,thu,fri',
            'start_time'       => 'required|date_format:H:i',
            'end_time'         => 'required|date_format:H:i|after:start_time',
            'academic_levels'  => 'nullable|array',
            'academic_levels.*'=> 'integer|min:1|max:7',
            'department_ids'   => 'nullable|array',
            'department_ids.*' => [Rule::exists('departments', 'id')->whereNull('deleted_at')],
            'department_names' => 'nullable|array',
            'department_names.*' => 'string|max:255',
        ]);

        $rule = $this->scheduleService->createRule($data);

        return response()->json([
            'message' => __('app.schedule_saved'),
            'data'    => $rule->load(['offering.course', 'room', 'instructor', 'departments']),
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json([
            'data' => ScheduleRule::with(['offering.course', 'offering.term', 'room', 'instructor', 'departments'])->findOrFail($id),
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $rule = ScheduleRule::findOrFail($id);

        $data = $request->validate([
            'course_name'      => 'sometimes|nullable|string|max:255',
            'course_code'      => 'sometimes|nullable|string|max:50',
            'type'             => 'sometimes|in:lecture,section,lab',
            'room_id'          => ['sometimes', Rule::exists('rooms', 'id')->whereNull('deleted_at')],
            'room_name'        => 'sometimes|nullable|string|max:255',
            'weekday'          => 'sometimes|in:sat,sun,mon,tue,wed,thu,fri',
            'start_time'       => 'sometimes|date_format:H:i',
            'end_time'         => 'sometimes|date_format:H:i',
            'academic_levels'  => 'nullable|array',
            'academic_levels.*'=> 'integer|min:1|max:7',
            'department_ids'   => 'nullable|array',
            'department_ids.*' => [Rule::exists('departments', 'id')->whereNull('deleted_at')],
            'department_names' => 'nullable|array',
            'department_names.*' => 'string|max:255',
        ]);

        $rule = $this->scheduleService->updateRule($rule, $data);

        return response()->json([
            'message' => __('app.schedule_saved'),
            'data'    => $rule->load(['offering.course', 'room', 'instructor', 'departments']),
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        ScheduleRule::findOrFail($id)->delete();
        return response()->json(['message' => __('app.schedule_deleted')]);
    }

    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|extensions:xlsx,csv',
        ]);

        $result = $this->importService->importSchedule(
            $request->file('file'),
            (bool) $request->boolean('dry_run', false),
        );

        return response()->json($result, $result['has_errors'] ? 422 : 200);
    }

    /** POST /api/sessions/{id}/cancel */
    public function cancelSession(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $session = ClassSession::findOrFail($id);
        $cancelled = $this->attendanceService->cancelSession($session, $request->input('reason'));

        return response()->json([
            'message' => __('app.session_cancelled'),
            'session' => $cancelled,
        ]);
    }
}
