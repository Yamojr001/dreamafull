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
