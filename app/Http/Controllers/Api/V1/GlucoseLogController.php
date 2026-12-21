<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreGlucoseLogRequest;
use App\Http\Resources\GlucoseLogResource;
use App\Services\GlucoseLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class GlucoseLogController extends Controller
{
    public function __construct(private readonly GlucoseLogService $logs) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_if($user === null, 401);

        return GlucoseLogResource::collection($user->glucoseLogs()->latest('logged_at')->paginate(50));
    }

    public function store(StoreGlucoseLogRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $log = $this->logs->record($user, $request->validated());

        return (new GlucoseLogResource($log))->response()->setStatusCode(201);
    }
}
