<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SetupController extends Controller
{
    /** GET /api/setup/status */
    public function status(): JsonResponse
    {
        $isSetup = User::exists();
        return response()->json(['is_setup' => $isSetup]);
    }

    /** POST /api/setup — creates the owner if none exists */
    public function setup(Request $request): JsonResponse
    {
        if (User::exists()) {
            return response()->json([
                'message' => __('app.setup_already_completed'),
                'code'    => 'ALREADY_SETUP',
            ], 409);
        }

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'role' => 'required|in:doctor,teaching_assistant',
        ]);

        $user = User::create([
            'id'   => Str::uuid()->toString(),
            'name' => $data['name'],
            'role' => $data['role'],
        ]);

        return response()->json([
            'message' => __('app.setup_success'),
            'user'    => $user,
        ], 201);
    }

    /** GET /api/me */
    public function me(): JsonResponse
    {
        $user = User::firstOrFail();
        return response()->json(['user' => $user]);
    }

    /** PATCH /api/me */
    public function updateMe(Request $request): JsonResponse
    {
        $user = User::firstOrFail();

        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'role' => 'sometimes|in:doctor,teaching_assistant',
        ]);

        $user->update($data);

        return response()->json([
            'message' => __('app.owner_updated'),
            'user'    => $user->fresh(),
        ]);
    }
}
