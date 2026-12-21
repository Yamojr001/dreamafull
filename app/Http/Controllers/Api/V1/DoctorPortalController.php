<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Doctor;
use App\Models\DoctorExport;
use App\Models\Share;
use App\Models\User;
use App\Services\DoctorShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;

final class DoctorPortalController extends Controller
{
    public function __construct(private readonly DoctorShareService $shares) {}

    /**
     * External Doctor self-registration; remains pending until verified by a Dreama admin.
     */
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'registration_number' => ['required', 'string', 'max:64', 'unique:doctors,registration_number'],
            'clinic' => ['required', 'string', 'max:160'],
            'phone' => ['required', 'string', 'max:32'],
            'email' => ['required', 'email:rfc', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:128'],
        ]);

        $user = User::query()->create([
            'name' => trim($validated['name']),
            'email' => strtolower(trim($validated['email'])),
            'phone' => trim($validated['phone']),
            'password' => Hash::make($validated['password']),
            'language' => 'en',
            'status' => 'active',
        ]);
        $user->assignRole('doctor');

        $doctor = Doctor::query()->create([
            'user_id' => $user->id,
            'registration_number' => strtoupper(trim($validated['registration_number'])),
            'clinic' => trim($validated['clinic']),
            'status' => 'pending',
        ]);

        return response()->json([
            'doctor_id' => $doctor->id,
            'status' => $doctor->status,
            'message' => 'Registration received. A Dreama administrator will verify your registration before activation.',
        ], 201);
    }

    public function redeem(Request $request): JsonResponse
    {
        $doctor = $this->requireVerifiedDoctor($request);
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:16'],
        ]);

        $share = $this->shares->redeemCode($doctor, $validated['code']);
        if ($share === null) {
            return response()->json([
                'message' => 'That share code is invalid, already redeemed, expired, or revoked.',
            ], 422);
        }

        return response()->json([
            'redeemed' => true,
            'share_id' => $share->id,
            'reference_id' => $share->reference_id,
            'expires_at' => $share->expires_at->toIso8601String(),
        ]);
    }

    public function patients(Request $request): JsonResponse
    {
        $doctor = $this->requireVerifiedDoctor($request);

        $shares = Share::query()
            ->where('doctor_id', $doctor->id)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->with('user')
            ->latest('redeemed_at')
            ->get();

        $rows = $shares->map(function (Share $s): array {
            $patient = $s->user;
            $latestScreening = $patient?->screenings()->latest()->first();
            $latestGlucose = $patient?->glucoseLogs()->latest('logged_at')->first();
            $lastDate = $latestGlucose?->logged_at ?? $latestScreening?->created_at;

            return [
                'share_id' => $s->id,
                'reference_id' => $s->reference_id,
                'age_band' => $latestScreening?->age_band ?? 'Not specified',
                'sex' => $latestScreening?->sex ?? $patient?->gender ?? 'Not specified',
                'latest_tier' => $latestScreening?->tier,
                'last_reading_at' => $lastDate?->toIso8601String(),
                'expires_at' => $s->expires_at->toIso8601String(),
                'allow_export' => (bool) $s->allow_export,
                'notify_big_changes' => (bool) $s->notify_big_changes,
            ];
        });

        return response()->json([
            'non_emergency_notice' => 'This portal is not an emergency service.',
            'doctor' => [
                'name' => $doctor->user?->name,
                'registration_number' => $doctor->registration_number,
                'clinic' => $doctor->clinic,
                'status' => $doctor->status,
            ],
            'data' => $rows,
        ]);
    }

    public function changesToReview(Request $request): JsonResponse
    {
        $doctor = $this->requireVerifiedDoctor($request);

        $shares = Share::query()
            ->where('doctor_id', $doctor->id)
            ->where('notify_big_changes', true)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->get();

        $items = [];
        foreach ($shares as $s) {
            $scope = (array) $s->scope;
            if (empty($scope['checkins'])) {
                continue;
            }
            $events = $s->user?->changeEvents()
                ->with('response')
                ->where('label', 'needs_attention')
                ->latest()
                ->take(5)
                ->get() ?? collect();

            foreach ($events as $ev) {
                $items[] = [
                    'share_id' => $s->id,
                    'patient_reference' => $s->reference_id,
                    'change_reference' => $ev->reference_id,
                    'signals' => $ev->signals,
                    'label' => $ev->label,
                    'reported_factors' => $ev->response?->factor_keys ?? [],
                    'created_at' => $ev->created_at?->toIso8601String(),
                ];
            }
        }

        return response()->json([
            'non_emergency_notice' => 'This portal is not an emergency service.',
            'data' => $items,
        ]);
    }

    public function exports(Request $request): JsonResponse
    {
        $doctor = $this->requireVerifiedDoctor($request);

        $rows = DoctorExport::query()
            ->where('doctor_id', $doctor->id)
            ->with('share')
            ->latest('created_at')
            ->take(50)
            ->get()
            ->map(fn (DoctorExport $e) => [
                'export_code' => $e->export_code,
                'patient_reference' => $e->share?->reference_id,
                'format' => $e->format,
                'watermark' => $e->watermark,
                'created_at' => $e->created_at?->toIso8601String(),
                'expires_at' => $e->expires_at?->toIso8601String(),
            ]);

        return response()->json([
            'non_emergency_notice' => 'This portal is not an emergency service.',
            'data' => $rows,
        ]);
    }

    public function record(Request $request, int $id): JsonResponse
    {
        $doctor = $this->requireVerifiedDoctor($request);
        $share = $this->findActiveShareForDoctor($doctor, $id);

        return response()->json($this->shares->buildDoctorPatientRecord($doctor, $share));
    }

    public function export(Request $request, int $id): Response|JsonResponse
    {
        $doctor = $this->requireVerifiedDoctor($request);
        $share = $this->findActiveShareForDoctor($doctor, $id);

        if (!$share->allow_export) {
            return response()->json([
                'message' => 'The patient did not enable downloads for this share.',
            ], 403);
        }

        $todayCount = DoctorExport::query()
            ->where('doctor_id', $doctor->id)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();

        if ($todayCount >= DoctorShareService::DAILY_EXPORT_LIMIT) {
            return response()->json([
                'message' => 'Daily export rate limit reached. Try again tomorrow.',
            ], 429);
        }

        $validated = $request->validate([
            'format' => ['required', 'in:pdf,csv'],
        ]);

        $built = $this->shares->generateExport($doctor, $share, $validated['format']);

        return response($built['content'], 200, [
            'Content-Type' => $built['mime'],
            'Content-Disposition' => 'attachment; filename="' . $built['filename'] . '"',
            'X-Dreama-Export-Code' => $built['export']->export_code,
        ]);
    }

    private function requireVerifiedDoctor(Request $request): Doctor
    {
        $user = $request->user();
        abort_if($user === null, 401);
        abort_unless($user->isDoctor(), 403, 'Doctor account required.');

        $doctor = $user->doctor;
        abort_if($doctor === null || $doctor->status !== 'verified', 403, 'Your doctor registration has not been verified yet.');

        return $doctor;
    }

    private function findActiveShareForDoctor(Doctor $doctor, int $shareId): Share
    {
        $share = Share::query()
            ->where('id', $shareId)
            ->where('doctor_id', $doctor->id)
            ->first();

        abort_if($share === null, 404, 'Shared record not found.');
        abort_if($share->revoked_at !== null, 403, 'This share has been revoked by the patient.');
        abort_if($share->expires_at->isPast(), 403, 'This share has expired.');

        return $share;
    }
}
