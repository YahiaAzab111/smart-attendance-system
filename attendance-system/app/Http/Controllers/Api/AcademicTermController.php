<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicTerm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AcademicTermController extends Controller
{
    public function index(): JsonResponse
    {
        $terms = AcademicTerm::orderBy('year', 'desc')
            ->orderBy('term_name')
            ->get();
        return response()->json(['data' => $terms]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'year'       => 'required|integer|min:2000|max:2100',
            'term_name'  => [
                'required',
                'string',
                'max:50',
                Rule::unique('terms_academic', 'term_name')
                    ->where(fn($q) => $q->where('year', $request->input('year'))->whereNull('deleted_at')),
            ],
            'start_date' => 'required|date_format:Y-m-d',
            'end_date'   => 'required|date_format:Y-m-d|after:start_date',
        ]);

        $term = DB::transaction(function () use ($data) {
            // first term created becomes current automatically
            $shouldBeCurrent = !AcademicTerm::exists();

            if ($shouldBeCurrent) {
                // clear any stale current flag (safety)
                AcademicTerm::where('is_current', 1)->update(['is_current' => 0]);
            }

            return AcademicTerm::create([
                'id'         => Str::uuid()->toString(),
                'year'       => $data['year'],
                'term_name'  => $data['term_name'],
                'start_date' => $data['start_date'],
                'end_date'   => $data['end_date'],
                'is_current' => $shouldBeCurrent ? 1 : 0,
            ]);
        });

        return response()->json([
            'message' => __('app.term_created'),
            'data'    => $term,
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        $term = AcademicTerm::findOrFail($id);
        return response()->json(['data' => $term]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $term = AcademicTerm::findOrFail($id);

        $effectiveYear = $request->input('year', $term->year);

        $data = $request->validate([
            'year'       => 'sometimes|integer|min:2000|max:2100',
            'term_name'  => [
                'sometimes',
                'string',
                'max:50',
                Rule::unique('terms_academic', 'term_name')
                    ->where(fn($q) => $q->where('year', $effectiveYear)->whereNull('deleted_at'))
                    ->ignore($term->id),
            ],
            'start_date' => 'sometimes|date_format:Y-m-d',
            'end_date'   => 'sometimes|date_format:Y-m-d',
        ]);

        $effectiveStart = $data['start_date'] ?? $term->start_date;
        $effectiveEnd   = $data['end_date']   ?? $term->end_date;

        if ($effectiveEnd <= $effectiveStart) {
            throw ValidationException::withMessages([
                'end_date' => 'نهاية الفصل لازم تكون بعد البداية.',
            ]);
        }

        if (array_key_exists('year', $data) && !array_key_exists('term_name', $data)) {
            $dup = AcademicTerm::where('year', $data['year'])
                ->where('term_name', $term->term_name)
                ->where('id', '!=', $term->id)
                ->exists();
            if ($dup) {
                throw ValidationException::withMessages([
                    'term_name' => 'الفصل ده موجود قبل كده.',
                ]);
            }
        }

        $term->update($data);

        return response()->json([
            'message' => __('app.term_updated'),
            'data'    => $term->fresh(),
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $term = AcademicTerm::findOrFail($id);
        $term->delete();

        return response()->json(['message' => __('app.term_deleted')]);
    }

    /** POST /api/terms/{id}/make-current */
    public function makeCurrent(string $id): JsonResponse
    {
        $term = AcademicTerm::findOrFail($id);

        DB::transaction(function () use ($term) {
            AcademicTerm::where('is_current', 1)->update(['is_current' => 0]);
            $term->update(['is_current' => 1]);
        });

        return response()->json([
            'message' => __('app.term_make_current'),
            'data'    => $term->fresh(),
        ]);
    }
}
