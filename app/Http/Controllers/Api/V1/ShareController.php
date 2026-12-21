<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Share;
use App\Models\ShareAccessLog;
use App\Services\DoctorShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ShareController extends Controller
{
    public function __construct(private readonly DoctorShareService $shares) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $list = $user->shares()
            ->with('doctor.user')
            ->latest()
            ->get()
            ->map(fn (Share $s) => $this->shares->serializeShareForPatient($s));

        return response()->json(['data' => $list]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $validated = $request->validate([
            'scope' => ['required', 'array'],
            'scope.results' => ['sometimes', 'boolean'],
            'scope.readings' => ['sometimes', 'boolean'],
            'scope.checkins' => ['sometimes', 'boolean'],
            'scope.ogtt' => ['sometimes', 'boolean'],
            'scope.notes' => ['sometimes', 'boolean'],
            'duration_days' => ['required', 'integer', 'in:7,30,90'],
            'allow_export' => ['sometimes', 'boolean'],
            'notify_big_changes' => ['sometimes', 'boolean'],
        ]);

        $created = $this->shares->createShare($user, $validated, $request->ip());

        return response()->json($created, 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $share = Share::query()->where('user_id', $user->id)->findOrFail($id);
        if ($share->revoked_at === null) {
            $share->update(['revoked_at' => now()]);
        }

        return response()->json([
            'revoked' => true,
            'share' => $this->shares->serializeShareForPatient($share->fresh() ?? $share),
        ]);
    }

    public function activity(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $share = Share::query()->where('user_id', $user->id)->findOrFail($id);
        $logs = $share->accessLogs()
            ->with('doctor.user')
            ->latest('created_at')
            ->get()
            ->map(fn (ShareAccessLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'export_code' => $log->export_code,
                'doctor_name' => $log->doctor?->user?->name ?? 'Verified Doctor',
                'clinic' => $log->doctor?->clinic,
                'registration_number' => $log->doctor?->registration_number,
                'created_at' => $log->created_at?->toIso8601String(),
            ]);

        return response()->json([
            'share_id' => $share->id,
            'reference_id' => $share->reference_id,
            'data' => $logs,
        ]);
    }
}
