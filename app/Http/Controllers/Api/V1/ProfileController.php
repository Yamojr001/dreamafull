<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Jobs\DeleteUserDataJob;
use App\Services\ExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ProfileController extends Controller
{
    public function __construct(private readonly ExportService $exports) {}

    public function show(Request $request): UserResource
    {
        $user = $request->user();
        abort_if($user === null, 401);

        return new UserResource($user);
    }

    public function update(UpdateProfileRequest $request): UserResource
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $user->update($request->validated());

        return new UserResource($user->fresh() ?? $user);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $rules = [
            'password' => ['required', 'string', 'min:8', 'max:128'],
        ];
        if ($user->password !== null) {
            $rules['current_password'] = ['required', 'string'];
        }

        $validated = $request->validate($rules, [
            'password.min' => 'Password must be at least 8 characters long.',
            'current_password.required' => 'Enter your current password to set a new one.',
        ]);

        if ($user->password !== null && !\Illuminate\Support\Facades\Hash::check((string) ($validated['current_password'] ?? ''), $user->password)) {
            return response()->json([
                'message' => 'Your current password is incorrect.',
            ], 422);
        }

        $user->update(['password' => $validated['password']]);

        return response()->json([
            'password_set' => true,
            'user' => new UserResource($user->fresh() ?? $user),
        ]);
    }

    public function export(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        return response()->json($this->exports->exportUserData($user));
    }

    public function destroy(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $userId = $user->id;
        DeleteUserDataJob::dispatch($userId);

        return response()->json([
            'deleted' => true,
            'message' => 'Your account and health data deletion request has been scheduled.',
        ], 202);
    }
}
