<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicTerm;
use App\Models\CourseOffering;
use App\Models\Department;
use App\Models\OfferingEnrollment;
use App\Models\Student;
use App\Services\EnrollmentSyncService;
use App\Services\RosterImportService;
use App\Support\ArabicHelper;
use App\Support\SqliteUdfRegistrar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StudentController extends Controller
{
    public function __construct(
        private EnrollmentSyncService $enrollmentSync,
        private RosterImportService   $importService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $query = Student::with('department')->orderBy('name');

        if ($q === '') {
            return response()->json(['data' => $query->get()]);
        }

        $normName = ArabicHelper::normalizeSearch($q);
        $normCode = ArabicHelper::normalizeUniversityId($q);

        if ($normName === '' && $normCode === '') {
            return response()->json(['data' => []]);
        }

        $connection = $query->getConnection();

        if (SqliteUdfRegistrar::supports($connection)) {
            $query->where(function ($sub) use ($normName, $normCode) {
                if ($normName !== '') {
                    $sub->orWhereRaw('INSTR(norm_ar_search(name), ?) > 0', [$normName]);
                }
                if ($normCode !== '') {
                    $sub->orWhereRaw('INSTR(norm_univ_id(university_id), ?) > 0', [$normCode]);
                }
            });

            return response()->json(['data' => $query->get()]);
        }

        $students = $query->get()->filter(function (Student $s) use ($normName, $normCode) {
            $nameMatch = $normName !== '' && str_contains(ArabicHelper::normalizeSearch($s->name), $normName);
            $codeMatch = $normCode !== '' && str_contains(ArabicHelper::normalizeUniversityId($s->university_id), $normCode);
            return $nameMatch || $codeMatch;
        })->values();

        return response()->json(['data' => $students]);
    }

    public function photo(string $id)
    {
        $student = Student::findOrFail($id);
        if (!$student->photo_path) {
            abort(404);
        }
        $path = storage_path('app/' . $student->photo_path);
        if (!is_file($path)) {
            abort(404);
        }
        return response()->file($path, [
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    private function resolveDepartmentId(?string $departmentId, ?string $departmentName): ?string
    {
        if ($departmentId) {
            return $departmentId;
        }
        $name = trim((string) $departmentName);
        if ($name === '' || in_array($name, ['عام', 'كل', 'الكل'], true)) {
            return null;
        }
        $existing = Department::all()->first(
            fn($d) => ArabicHelper::normalizeArabic($d->name) === ArabicHelper::normalizeArabic($name)
        );
        return $existing?->id ?? Department::create(['id' => Str::uuid()->toString(), 'name' => $name])->id;
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->has('university_id')) {
            $request->merge([
                'university_id' => ArabicHelper::normalizeUniversityId((string) $request->input('university_id')),
            ]);
        }

        $data = $request->validate([
            'university_id'     => ['required', 'string', 'max:50', Rule::unique('students', 'university_id')->whereNull('deleted_at')],
            'name'              => 'required|string|max:255',
            'email'             => 'nullable|email|max:255',
            'department_id'     => ['nullable', Rule::exists('departments', 'id')->whereNull('deleted_at')],
            'department_name'   => 'nullable|string|max:255',
            'offering_id'       => ['nullable', Rule::exists('offerings_course', 'id')->whereNull('deleted_at')],
            'academic_level'    => 'required|integer|min:1|max:7',
            'enrollment_status' => 'nullable|in:active,suspended,graduated,withdrawn',
        ]);

        $student = DB::transaction(function () use ($data) {
            $student = Student::create([
                'id'                => Str::uuid()->toString(),
                'university_id'     => $data['university_id'],
                'name'              => trim($data['name']),
                'email'             => $data['email'] ?? null,
                'department_id'     => $this->resolveDepartmentId($data['department_id'] ?? null, $data['department_name'] ?? null),
                'academic_level'    => $data['academic_level'],
                'enrollment_status' => $data['enrollment_status'] ?? 'active',
            ]);

            // Auto-sync enrollments for current term
            $this->enrollmentSync->syncStudent($student);

            // إضافة من صفحة مادة: تسجيل يدوي صريح في نفس المعاملة،
            // من غير طلب تاني ومن غير استيراد CSV داخلي.
            if (!empty($data['offering_id'])) {
                $offering = CourseOffering::findOrFail($data['offering_id']);
                $currentTerm = AcademicTerm::current();
                if (!$currentTerm || $offering->term_id !== $currentTerm->id) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'offering_id' => 'المادة دي مش من الترم الحالي.',
                    ]);
                }
                $existing = OfferingEnrollment::withTrashed()
                    ->where('offering_id', $offering->id)
                    ->where('student_id', $student->id)
                    ->first();
                if ($existing) {
                    $existing->restore();
                    $existing->update(['status' => 'confirmed', 'source' => 'manual']);
                } else {
                    OfferingEnrollment::create([
                        'id' => Str::uuid()->toString(),
                        'offering_id' => $offering->id,
                        'student_id' => $student->id,
                        'status' => 'confirmed',
                        'source' => 'manual',
                    ]);
                }
            }

            return $student;
        });

        return response()->json([
            'message' => __('app.student_created'),
            'data'    => $student->load('department'),
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json([
            'data' => Student::with('department')->findOrFail($id),
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $student = Student::findOrFail($id);

        if ($request->has('university_id')) {
            $request->merge([
                'university_id' => ArabicHelper::normalizeUniversityId((string) $request->input('university_id')),
            ]);
        }

        $data = $request->validate([
            'university_id'     => ['sometimes', 'string', 'max:50', Rule::unique('students', 'university_id')->whereNull('deleted_at')->ignore($student->id)],
            'name'              => 'sometimes|string|max:255',
            'email'             => 'nullable|email|max:255',
            'department_id'     => ['sometimes', 'nullable', Rule::exists('departments', 'id')->whereNull('deleted_at')],
            'department_name'   => 'sometimes|nullable|string|max:255',
            'academic_level'    => 'sometimes|integer|min:1|max:7',
            'enrollment_status' => 'nullable|in:active,suspended,graduated,withdrawn',
        ]);

        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }
        if (array_key_exists('department_name', $data)) {
            $data['department_id'] = $this->resolveDepartmentId(null, $data['department_name']);
            unset($data['department_name']);
        }

        $student->update($data);

        // Re-sync in case level/dept changed
        $this->enrollmentSync->syncStudent($student->fresh());

        return response()->json([
            'message' => __('app.student_updated'),
            'data'    => $student->load('department'),
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        Student::findOrFail($id)->delete();
        return response()->json(['message' => __('app.student_deleted')]);
    }

    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|extensions:xlsx,csv',
        ]);

        $result = $this->importService->importStudents(
            $request->file('file'),
            (bool) $request->boolean('dry_run', false),
        );

        return response()->json($result, $result['has_errors'] ? 422 : 200);
    }
}
