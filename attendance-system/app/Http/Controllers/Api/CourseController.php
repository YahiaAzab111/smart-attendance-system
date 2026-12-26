<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicTerm;
use App\Models\Course;
use App\Models\CourseOffering;
use App\Models\OfferingEnrollment;
use App\Models\Student;
use App\Services\EnrollmentSyncService;
use App\Services\RosterImportService;
use App\Support\ArabicHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CourseController extends Controller
{
    public function __construct(
        protected EnrollmentSyncService $enrollmentSync,
        protected RosterImportService $importService
    ) {}

    /**
     * GET /api/courses
     * Offerings of the current term with student counts, also by specialization.
     */
    public function index(Request $request): JsonResponse
    {
        $term = AcademicTerm::current();
        if (!$term) {
            return response()->json(['data' => []]);
        }

        $offerings = CourseOffering::with(['course', 'scheduleRules.departments', 'enrollments' => function ($q) {
            $q->where('status', 'confirmed');
        }, 'enrollments.student.department'])
            ->where('term_id', $term->id)
            ->get();

        $data = $offerings->map(function ($offering) {
            $students = $offering->enrollments->map(fn($e) => $e->student)->filter();
            $bySpecialization = $students->groupBy(function ($s) {
                return $s->department?->name ?? 'عام';
            })->map->count();

            return [
                'offering_id' => $offering->id,
                'course_id' => $offering->course_id,
                'course_code' => $offering->course?->code,
                'course_name' => $offering->course?->name,
                'students_count' => $students->count(),
                'students_by_specialization' => $bySpecialization,
                // تسجيلات المادة مع نفس الرد: الفرونت كان بيطلب طلاب كل
                // مادة بطلب لوحده (N طلب) عشان يبني خريطة التسجيلات
                'enrollments' => $offering->enrollments->filter(fn($e) => $e->student)->map(fn($e) => [
                    'enrollment_id' => $e->id,
                    'student_id' => $e->student_id,
                    'source' => $e->source,
                    'status' => $e->status,
                ])->values(),
            ];
        });

        return response()->json(['data' => $data]);
    }

    /**
     * GET /api/courses/{offering}/students
     * List enrolled students for an offering.
     */
    public function students(string $offeringId): JsonResponse
    {
        $offering = CourseOffering::findOrFail($offeringId);

        $enrollments = OfferingEnrollment::with('student.department')
            ->where('offering_id', $offeringId)
            ->where('status', 'confirmed')
            ->whereHas('student')
            ->get();

        $students = $enrollments->map(function ($e) {
            return [
                'enrollment_id' => $e->id,
                'student_id' => $e->student->id,
                'university_id' => $e->student->university_id,
                'name' => $e->student->name,
                'academic_level' => $e->student->academic_level,
                'specialization' => $e->student->department?->name,
                'source' => $e->source,
                'status' => $e->status,
            ];
        });

        return response()->json(['data' => $students]);
    }

    /**
     * POST /api/courses/{offering}/students
     * Manual enroll student into offering by university_id.
     */
    public function enrollStudent(Request $request, string $offeringId): JsonResponse
    {
        $offering = CourseOffering::findOrFail($offeringId);

        $validated = $request->validate([
            'university_id' => 'nullable|string',
            'student_id' => 'nullable|string',
        ]);

        $currentTerm = AcademicTerm::current();
        if (!$currentTerm || $offering->term_id !== $currentTerm->id) {
            return response()->json([
                'message' => 'المادة دي مش من الترم الحالي، فمش هتظهر في قائمة المواد.',
                'code' => 'TERM_NOT_CURRENT',
            ], 422);
        }

        $student = !empty($validated['student_id'])
            ? Student::find($validated['student_id'])
            : Student::where('university_id', ArabicHelper::normalizeUniversityId((string) ($validated['university_id'] ?? '')))->first();

        if (!$student) {
            return response()->json([
                'message' => 'الطالب مش مسجّل في السيستم.',
                'code' => 'STUDENT_NOT_FOUND',
            ], 404);
        }

        if (($student->enrollment_status ?? 'active') !== 'active') {
            return response()->json([
                'message' => 'الطالب ده مش نشط حاليًا، فمش هيقدر يتسجل حضوره. فعّله الأول من صفحة الطلاب.',
                'code' => 'STUDENT_INACTIVE',
            ], 422);
        }

        $existing = OfferingEnrollment::withTrashed()
            ->where('offering_id', $offering->id)
            ->where('student_id', $student->id)
            ->first();

        if ($existing) {
            if ($existing->status === 'confirmed' && !$existing->trashed()) {
                // تسجيل مؤكد موجود فعلًا (غالبًا اتعمل تلقائيًا عند إنشاء
                // الطالب بمطابقة الفرقة/التخصص، وبعدين الواجهة حاولت
                // تسجله يدويًا في نفس المادة): دي مش غلطة، الطالب في
                // المادة خلاص، فنرجع نجاح بدل خطأ «موجود بالفعل».
                // إضافة صريحة من الدكتور = تسجيل يدوي مؤهل للاسكان
                // حتى لو التسجيل الأصلي اتعمل تلقائيًا بمطابقة موعد.
                if ($existing->source !== 'manual') {
                    $existing->update(['source' => 'manual']);
                }
                return response()->json([
                    'message' => __('app.enrollment_already_exists'),
                    'code' => 'ALREADY_ENROLLED',
                    'data' => [
                        'enrollment_id' => $existing->id,
                        'student' => $student->load('department'),
                        'source' => 'manual',
                        'status' => 'confirmed',
                    ],
                ]);
            }
            $existing->restore();
            $existing->update([
                'status' => 'confirmed',
                'source' => 'manual',
            ]);
            $enrollment = $existing;
        } else {
            $enrollment = OfferingEnrollment::create([
                'id' => Str::uuid()->toString(),
                'offering_id' => $offering->id,
                'student_id' => $student->id,
                'status' => 'confirmed',
                'source' => 'manual',
            ]);
        }

        return response()->json([
            'message' => __('app.enrollment_updated'),
            'data' => [
                'enrollment_id' => $enrollment->id,
                'student' => $student->load('department'),
                'source' => 'manual',
                'status' => 'confirmed',
            ],
        ], 201);
    }

    /**
     * POST /api/courses/{offering}/students/import
     */
    public function importStudents(Request $request, string $offeringId): JsonResponse
    {
        $offering = CourseOffering::findOrFail($offeringId);

        $request->validate([
            'file' => 'required|file|extensions:xlsx,csv',
        ]);

        $result = $this->importService->importEnrollments(
            $request->file('file'),
            $offering,
            (bool) $request->boolean('dry_run', false)
        );

        return response()->json($result, $result['has_errors'] ? 422 : 200);
    }
}
