<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\User;
use App\Policies\AdminAccess;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AdminOverviewController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function overview(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null || !AdminAccess::canViewOverview($user), 403);

        $tiers = DB::table('v_analyst_screenings')
            ->select('tier', DB::raw('COUNT(*) as total'))
            ->whereNotNull('tier')
            ->groupBy('tier')
            ->pluck('total', 'tier');

        $ogttStarted = DB::table('v_analyst_ogtt')->count();
        $ogttCompleted = DB::table('v_analyst_ogtt')->where('status', 'completed')->count();

        return response()->json([
            'screenings_completed' => DB::table('v_analyst_screenings')->count(),
            'tier_distribution' => $tiers,
            'open_alerts' => Alert::query()->where('status', 'open')->count(),
            'ogtt_started' => $ogttStarted,
            'ogtt_completed' => $ogttCompleted,
            'ogtt_completion_rate' => $ogttStarted > 0 ? round(($ogttCompleted / $ogttStarted) * 100, 1) : 0.0,
        ]);
    }

    /**
     * Queries strictly the de-identified v_analyst_screenings SQL view (zero PII).
     */
    public function screenings(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null || !AdminAccess::canViewHealthAggregates($user), 403);

        $query = DB::table('v_analyst_screenings')->orderByDesc('created_at');
        if ($request->filled('tier')) {
            $query->where('tier', (string) $request->input('tier'));
        }
        if ($request->filled('state')) {
            $query->where('state', (string) $request->input('state'));
        }

        return response()->json($query->paginate(25));
    }

    /**
     * Queries strictly the de-identified v_analyst_ogtt SQL view (zero PII).
     */
    public function ogtt(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null || !AdminAccess::canViewHealthAggregates($user), 403);

        $query = DB::table('v_analyst_ogtt')->orderByDesc('created_at');
        if ($request->filled('overall_category')) {
            $query->where('overall_category', (string) $request->input('overall_category'));
        }

        return response()->json($query->paginate(25));
    }

    public function alerts(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null || !AdminAccess::canManageAlerts($user), 403);

        $query = Alert::query()->latest();
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return response()->json($query->paginate(25));
    }

    public function reviewAlert(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null || !AdminAccess::canManageAlerts($user), 403);

        $data = $request->validate([
            'status' => ['required', 'in:in_review,resolved'],
        ]);

        $alert = Alert::query()->findOrFail($id);
        $alert->update([
            'status' => $data['status'],
            'assigned_to' => $user->id,
            'reviewed_at' => now(),
        ]);

        $this->audit->record($user, 'alert.reviewed', $alert->reference_id, ['status' => $data['status']]);

        return response()->json($alert->fresh());
    }

    /**
     * Restricted strictly to super_admin and support — NEVER exposed to analysts or clinicians.
     * Never joins or exposes health data.
     */
    public function users(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null || !AdminAccess::canManageUsers($user), 403);

        $rows = User::query()
            ->select(['id', 'name', 'email', 'phone', 'language', 'state', 'status', 'created_at'])
            ->latest()
            ->paginate(25);

        return response()->json($rows);
    }
}
