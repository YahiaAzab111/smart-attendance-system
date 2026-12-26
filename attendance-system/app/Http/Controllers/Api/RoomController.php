<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Room;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class RoomController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Room::orderBy('name')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name'     => ['required', 'string', 'max:255', Rule::unique('rooms', 'name')->whereNull('deleted_at')],
            'type'     => 'nullable|in:classroom,hall,lab',
            'capacity' => 'nullable|integer|min:1',
        ]);

        $room = Room::create([
            'id'       => Str::uuid()->toString(),
            'name'     => $data['name'],
            'type'     => $data['type'] ?? null,
            'capacity' => $data['capacity'] ?? null,
        ]);

        return response()->json([
            'message' => __('app.room_created'),
            'data'    => $room,
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => Room::findOrFail($id)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $room = Room::findOrFail($id);
        $data = $request->validate([
            'name'     => ['sometimes', 'string', 'max:255', Rule::unique('rooms', 'name')->whereNull('deleted_at')->ignore($room->id)],
            'type'     => 'nullable|in:classroom,hall,lab',
            'capacity' => 'nullable|integer|min:1',
        ]);
        $room->update($data);

        return response()->json([
            'message' => __('app.room_updated'),
            'data'    => $room->fresh(),
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        Room::findOrFail($id)->delete();
        return response()->json(['message' => __('app.room_deleted')]);
    }
}
