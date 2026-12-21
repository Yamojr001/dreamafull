<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreScreeningRequest;
use App\Http\Requests\SyncScreeningsRequest;
use App\Http\Resources\ScreeningResource;
use App\Models\Screening;
use App\Services\ScreeningService;
use App\Services\SyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class ScreeningController extends Controller
{
    public function __construct(
        private readonly ScreeningService $screenings,
        private readonly SyncService $sync,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $rows = $user->screenings()->latest()->paginate(25);

        return ScreeningResource::collection($rows);
    }

    public function store(StoreScreeningRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $screening = $this->screenings->create($user, $request->validated());

        return (new ScreeningResource($screening))->response()->setStatusCode(201);
    }

    public function sync(SyncScreeningsRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        /** @var list<array<string, mixed>> $items */
        $items = $request->validated('items');
        $synced = $this->sync->syncBatch($user, $items);

        return response()->json([
            'results' => array_map(static fn (array $row): array => [
                'client_uuid' => $row['client_uuid'],
                'record' => new ScreeningResource($row['screening']),
                'changed' => $row['changed'],
                'previous_tier' => $row['previous_tier'],
            ], $synced),
        ]);
    }

    public function show(Request $request, string $id): ScreeningResource
    {
        $screening = Screening::query()
            ->where('reference_id', $id)
            ->when(ctype_digit($id), fn ($q) => $q->orWhere('id', (int) $id))
            ->firstOrFail();

        Gate::authorize('view', $screening);

        return new ScreeningResource($screening);
    }
}
