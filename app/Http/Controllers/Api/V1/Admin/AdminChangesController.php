<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Doctor;
use App\Services\AdminChangesAnalyticsService;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminChangesController extends Controller
{
    public function __construct(
        private readonly AdminChangesAnalyticsService $analytics,
        private readonly AuditLogger $audit,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $staff = $this->requireChangesAccess($request);
        $this->audit->record($staff, 'admin.changes.overview_viewed', 'changes');

        return response()->json($this->analytics->overview($staff, $this->extractFilters($request)));
    }

    public function factors(Request $request): JsonResponse
    {
        $this->requireChangesAccess($request);

        return response()->json($this->analytics->factors($this->extractFilters($request)));
    }

    public function quality(Request $request): JsonResponse
    {
        $this->requireChangesAccess($request);

        return response()->json($this->analytics->quality($this->extractFilters($request)));
    }

    public function tuning(Request $request): JsonResponse
    {
        $this->requireChangesAccess($request);

        return response()->json($this->analytics->tuning($this->extractFilters($request)));
    }

    public function doctors(Request $request): JsonResponse
    {
        $staff = $request->user();
        abort_if($staff === null, 401);
        abort_unless($staff->hasAnyRole(['super_admin', 'admin', 'clinician']), 403, 'Only clinicians and admins may review doctor registrations.');

        $rows = Doctor::query()
            ->with('user')
            ->latest()
            ->get()
            ->map(fn (Doctor $d) => [
                'id' => $d->id,
                'name' => $d->user?->name,
                'email' => $d->user?->email,
                'phone' => $d->user?->phone,
                'registration_number' => $d->registration_number,
                'clinic' => $d->clinic,
                'status' => $d->status,
                'verified_at' => $d->verified_at?->toIso8601String(),
                'created_at' => $d->created_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $rows]);
    }

    public function verifyDoctor(Request $request, int $id): JsonResponse
    {
        $staff = $request->user();
        abort_if($staff === null, 401);
        abort_unless($staff->hasAnyRole(['super_admin', 'admin', 'clinician']), 403, 'Only clinicians and admins may verify doctors.');

        $doctor = Doctor::query()->findOrFail($id);
        $validated = $request->validate([
            'status' => ['required', 'in:verified,suspended'],
        ]);

        $doctor->update([
            'status' => $validated['status'],
            'verified_by' => $staff->id,
            'verified_at' => $validated['status'] === 'verified' ? now() : null,
        ]);

        $this->audit->record($staff, 'admin.doctor.' . $validated['status'], "doctor:{$doctor->id}", [
            'registration_number' => $doctor->registration_number,
        ]);

        return response()->json([
            'id' => $doctor->id,
            'status' => $doctor->status,
            'verified_at' => $doctor->verified_at?->toIso8601String(),
        ]);
    }

    private function requireChangesAccess(Request $request): \App\Models\User
    {
        $staff = $request->user();
        abort_if($staff === null, 401);
        // Spec Section 7: Support has NO access to survey data
        abort_unless($staff->hasAnyRole(['super_admin', 'admin', 'clinician', 'analyst']), 403, 'Your role does not have access to Change Check-in analytics.');

        return $staff;
    }

    /** @return array<string, mixed> */
    private function extractFilters(Request $request): array
    {
        return [
            'days' => $request->query('days', 90),
            'state' => $request->query('state'),
            'age_band' => $request->query('age_band'),
            'signal' => $request->query('signal'),
        ];
    }
}
