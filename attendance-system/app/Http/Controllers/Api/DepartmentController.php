<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DepartmentController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Department::orderBy('name')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('departments', 'name')->whereNull('deleted_at')],
        ]);

        $dept = Department::create([
            'id'   => Str::uuid()->toString(),
            'name' => $data['name'],
        ]);

        return response()->json([
            'message' => __('app.department_created'),
            'data'    => $dept,
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => Department::findOrFail($id)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $dept = Department::findOrFail($id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('departments', 'name')->whereNull('deleted_at')->ignore($dept->id)],
        ]);
        $dept->update($data);

        return response()->json([
            'message' => __('app.department_updated'),
            'data'    => $dept->fresh(),
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        Department::findOrFail($id)->delete();
        return response()->json(['message' => __('app.department_deleted')]);
    }
}
