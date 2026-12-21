<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\OgttBaselineRequest;
use App\Http\Requests\OgttSecondReadingRequest;
use App\Http\Requests\StartOgttRequest;
use App\Http\Resources\OgttTestResource;
use App\Models\OgttTest;
use App\Services\OgttService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class OgttController extends Controller
{
    public function __construct(private readonly OgttService $ogtt) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_if($user === null, 401);

        return OgttTestResource::collection($user->ogttTests()->latest()->paginate(25));
    }

    public function store(StartOgttRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $test = $this->ogtt->start($user, $request->validated());

        return (new OgttTestResource($test))->response()->setStatusCode(201);
    }

    public function show(string $id): OgttTestResource
    {
        $test = $this->findTest($id);
        Gate::authorize('view', $test);

        return new OgttTestResource($test);
    }

    public function baseline(OgttBaselineRequest $request, string $id): OgttTestResource
    {
        $test = $this->findTest($id);
        Gate::authorize('update', $test);

        return new OgttTestResource($this->ogtt->recordBaseline($test, $request->validated()));
    }

    public function drinkStarted(Request $request, string $id): OgttTestResource
    {
        $test = $this->findTest($id);
        Gate::authorize('update', $test);

        $data = $request->validate([
            'drink_started_at' => ['required', 'date'],
        ]);

        return new OgttTestResource($this->ogtt->markDrinkStarted($test, (string) $data['drink_started_at']));
    }

    public function secondReading(OgttSecondReadingRequest $request, string $id): OgttTestResource
    {
        $test = $this->findTest($id);
        Gate::authorize('update', $test);

        return new OgttTestResource($this->ogtt->recordSecondReading($test, $request->validated()));
    }

    public function abandon(Request $request, string $id): OgttTestResource
    {
        $test = $this->findTest($id);
        Gate::authorize('update', $test);

        $data = $request->validate([
            'abandon_reason' => ['required', 'in:ate_or_drank,vomited,unwell,ran_out_of_time,other'],
        ]);

        return new OgttTestResource($this->ogtt->abandon($test, (string) $data['abandon_reason']));
    }

    private function findTest(string $id): OgttTest
    {
        return OgttTest::query()
            ->where('reference_id', $id)
            ->when(ctype_digit($id), fn ($q) => $q->orWhere('id', (int) $id))
            ->firstOrFail();
    }
}
