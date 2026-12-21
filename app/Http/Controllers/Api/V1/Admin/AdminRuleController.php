<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\RuleVersion;
use App\Policies\AdminAccess;
use App\Services\RulePublishingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminRuleController extends Controller
{
    public function __construct(private readonly RulePublishingService $publishing) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null || !AdminAccess::canDraftRules($user), 403);

        return response()->json([
            'data' => RuleVersion::query()->latest('id')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null || !AdminAccess::canDraftRules($user), 403);

        $data = $request->validate([
            'version' => ['required', 'string', 'max:32', 'unique:rule_versions,version'],
            'rules' => ['required', 'array'],
        ]);

        $rv = $this->publishing->createDraft($user, (string) $data['version'], (array) $data['rules']);

        return response()->json($rv, 201);
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null || !AdminAccess::canDraftRules($user), 403);

        $rv = RuleVersion::query()->findOrFail($id);

        return response()->json($this->publishing->submitForReview($user, $rv));
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null || !AdminAccess::canApproveOrPublishRules($user), 403);

        $rv = RuleVersion::query()->findOrFail($id);

        return response()->json($this->publishing->approve($user, $rv));
    }

    public function publish(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null || !AdminAccess::canApproveOrPublishRules($user), 403);

        $rv = RuleVersion::query()->findOrFail($id);

        return response()->json($this->publishing->publish($user, $rv));
    }
}
