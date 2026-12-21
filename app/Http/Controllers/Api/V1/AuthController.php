<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Events\OtpCodeGenerated;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RequestOtpRequest;
use App\Http\Requests\VerifyOtpRequest;
use App\Http\Resources\UserResource;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TotpVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;

final class AuthController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function requestOtp(RequestOtpRequest $request): JsonResponse
    {
        $phone = $request->input('phone');
        $email = $request->input('email');
        $channel = $phone !== null ? 'sms' : 'email';
        $destination = strtolower(trim((string) ($phone ?? $email)));
        $identifierHash = hash('sha256', "{$channel}:{$destination}");
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        OtpCode::query()->create([
            'identifier_hash' => $identifierHash,
            'channel' => $channel,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(10),
        ]);

        OtpCodeGenerated::dispatch($channel, $destination, $code, (string) $request->input('language', 'en'));

        return response()->json([
            'sent' => true,
            'expires_in_seconds' => 600,
        ]);
    }

    public function verifyOtp(VerifyOtpRequest $request): JsonResponse
    {
        $phone = $request->input('phone');
        $email = $request->input('email');
        $channel = $phone !== null ? 'sms' : 'email';
        $destination = strtolower(trim((string) ($phone ?? $email)));
        $identifierHash = hash('sha256', "{$channel}:{$destination}");

        $otp = OtpCode::query()
            ->where('identifier_hash', $identifierHash)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if ($otp === null || $otp->attempts >= 5 || !Hash::check((string) $request->input('code'), $otp->code_hash)) {
            $otp?->increment('attempts');

            return response()->json([
                'message' => 'That verification code is incorrect or expired. Request a new code and try again.',
            ], 422);
        }

        $otp->update(['consumed_at' => now()]);

        $user = $channel === 'sms'
            ? User::query()->firstOrCreate(
                ['phone' => $destination],
                ['language' => (string) $request->input('language', 'en'), 'status' => 'active'],
            )
            : User::query()->firstOrCreate(
                ['email' => $destination],
                ['language' => (string) $request->input('language', 'en'), 'status' => 'active'],
            );

        if ($user->status !== 'active') {
            return response()->json(['message' => 'This account is suspended. Contact support.'], 403);
        }

        $token = $user->createToken('dreama-member')->plainTextToken;

        return response()->json([
            'requires_two_factor' => false,
            'token' => $token,
            'user' => new UserResource($user),
        ]);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $email = strtolower(trim((string) $request->input('email')));
        $user = User::query()->where('email', $email)->first();

        if ($user === null || $user->password === null || !Hash::check((string) $request->input('password'), $user->password)) {
            return response()->json([
                'message' => 'Email or password is incorrect. Check your details and try again.',
            ], 422);
        }

        if ($user->status !== 'active') {
            return response()->json(['message' => 'This account is suspended.'], 403);
        }

        // Staff accounts MUST complete two-step sign-in (TOTP or single-use backup code)
        if ($user->isStaff()) {
            $totp = $request->input('totp_code');
            $backup = $request->input('backup_code');

            if ($totp === null && $backup === null) {
                return response()->json([
                    'requires_two_factor' => true,
                    'token' => null,
                    'user' => null,
                ]);
            }

            $verified = false;
            if (is_string($totp) && is_string($user->two_factor_secret)) {
                $verified = TotpVerifier::verify($user->two_factor_secret, $totp);
            } elseif (is_string($backup) && is_array($user->two_factor_recovery_codes)) {
                $codes = $user->two_factor_recovery_codes;
                $idx = array_search($backup, $codes, true);
                if ($idx !== false) {
                    unset($codes[$idx]);
                    $user->update(['two_factor_recovery_codes' => array_values($codes)]);
                    $verified = true;
                }
            }

            if (!$verified) {
                return response()->json([
                    'message' => 'Verification code is invalid. Check your authenticator app or use a backup code.',
                ], 422);
            }

            $token = $user->createToken('dreama-staff')->plainTextToken;
            $this->audit->record($user, 'staff.signed_in', "user:{$user->id}");

            return response()->json([
                'requires_two_factor' => false,
                'token' => $token,
                'user' => new UserResource($user),
            ]);
        }

        $token = $user->createToken('dreama-member')->plainTextToken;

        return response()->json([
            'requires_two_factor' => false,
            'token' => $token,
            'user' => new UserResource($user),
        ]);
    }

    public function logout(Request $request): Response
    {
        $user = $request->user();
        if ($user !== null) {
            if ($user->isStaff()) {
                $this->audit->record($user, 'staff.signed_out', "user:{$user->id}");
            }
            $user->currentAccessToken()?->delete();
        }

        return response()->noContent();
    }
}
