<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Events\OtpCodeGenerated;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RequestOtpRequest;
use App\Http\Requests\VerifyOtpRequest;
use App\Http\Resources\UserResource;
use App\Mail\OtpCodeMail;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TotpVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

final class AuthController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function requestOtp(RequestOtpRequest $request): JsonResponse
    {
        $resolved = $this->resolveEmailDestination(
            $request->input('email'),
            $request->input('username'),
            mustExistForUsername: true,
        );
        if ($resolved === null) {
            return response()->json([
                'message' => 'No account was found with that username. Check the spelling or sign in with your email address.',
            ], 422);
        }

        $destination = $resolved['email'];
        $language = (string) $request->input('language', $resolved['user']?->language ?? 'en');
        $this->issueAndSendOtp('email', $destination, $language);

        return response()->json([
            'sent' => true,
            'expires_in_seconds' => 600,
            'masked_email' => self::maskEmail($destination),
        ]);
    }

    public function verifyOtp(VerifyOtpRequest $request): JsonResponse
    {
        $resolved = $this->resolveEmailDestination(
            $request->input('email'),
            $request->input('username'),
            mustExistForUsername: true,
        );
        if ($resolved === null) {
            return response()->json([
                'message' => 'No account was found with that username.',
            ], 422);
        }

        $destination = $resolved['email'];
        if (!$this->verifyAndConsumeOtp('email', $destination, (string) $request->input('code'))) {
            return response()->json([
                'message' => 'That verification code is incorrect or expired. Request a new code and try again.',
            ], 422);
        }

        $user = $resolved['user'] ?? User::query()->firstOrCreate(
            ['email' => $destination],
            ['language' => (string) $request->input('language', 'en'), 'status' => 'active'],
        );

        if ($user->status !== 'active') {
            return response()->json(['message' => 'This account is suspended. Contact support.'], 403);
        }

        $updates = [];
        if ($request->filled('name') && $user->name === null) {
            $updates['name'] = trim((string) $request->input('name'));
        }
        if ($request->filled('gender') && $user->gender === null) {
            $updates['gender'] = (string) $request->input('gender');
        }
        if ($updates !== []) {
            $user->update($updates);
        }

        $token = $user->createToken('dreama-member')->plainTextToken;

        return response()->json([
            'requires_two_factor' => false,
            'token' => $token,
            'user' => new UserResource($user->fresh() ?? $user),
        ]);
    }

    /**
     * Two-Factor Authentication using BOTH Password (Factor 1) AND Email OTP (Factor 2)
     * for both staff and password-enabled members, accepting either Email or Username.
     * Staff may also complete Factor 2 with a TOTP authenticator code or single-use backup code.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $user = $this->findUserByEmailOrUsername(
            $request->input('email'),
            $request->input('username'),
        );

        if ($user === null || $user->password === null || !Hash::check((string) $request->input('password'), $user->password)) {
            return response()->json([
                'message' => 'Email/username or password is incorrect. Check your details and try again.',
            ], 422);
        }

        if ($user->status !== 'active') {
            return response()->json(['message' => 'This account is suspended.'], 403);
        }

        if ($user->isDoctor()) {
            $doctor = $user->doctor;
            if ($doctor === null || $doctor->status !== 'verified') {
                return response()->json([
                    'message' => 'Your doctor account is awaiting verification by a Dreama administrator.',
                ], 403);
            }
        }

        $otpCode = $request->input('otp_code');
        $totp = $request->input('totp_code');
        $backup = $request->input('backup_code');
        $language = (string) $request->input('language', $user->language ?? 'en');

        // Step 1: Password verified -> send 6-digit Email OTP for mandatory 2FA
        if ($otpCode === null && $totp === null && $backup === null) {
            if ($user->email !== null) {
                $this->issueAndSendOtp('email_2fa', strtolower($user->email), $language);
            }

            return response()->json([
                'requires_two_factor' => true,
                'otp_sent' => $user->email !== null,
                'expires_in_seconds' => 600,
                'masked_email' => $user->email !== null ? self::maskEmail($user->email) : null,
                'two_factor_methods' => $user->isStaff()
                    ? ['email_otp', 'totp', 'backup_code']
                    : ['email_otp'],
                'token' => null,
                'user' => null,
            ]);
        }

        // Step 2: Verify second factor (Email OTP for everyone; TOTP / backup code also accepted for staff)
        $verified = false;
        if (is_string($otpCode) && $user->email !== null) {
            $verified = $this->verifyAndConsumeOtp('email_2fa', strtolower($user->email), $otpCode);
        } elseif ($user->isStaff() && is_string($totp) && is_string($user->two_factor_secret)) {
            $verified = TotpVerifier::verify($user->two_factor_secret, $totp);
        } elseif ($user->isStaff() && is_string($backup) && is_array($user->two_factor_recovery_codes)) {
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
                'message' => 'Verification code is invalid or expired. Check your email OTP code and try again.',
            ], 422);
        }

        $tokenName = $user->isStaff() ? 'dreama-staff' : 'dreama-member';
        $token = $user->createToken($tokenName)->plainTextToken;

        if ($user->isStaff()) {
            $this->audit->record($user, 'staff.signed_in', "user:{$user->id}");
        }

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

    private function issueAndSendOtp(string $channel, string $email, string $language): void
    {
        $identifierHash = hash('sha256', "{$channel}:{$email}");
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        OtpCode::query()->create([
            'identifier_hash' => $identifierHash,
            'channel' => $channel,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(10),
        ]);

        Mail::to($email)->send(new OtpCodeMail($code, $language, 10));
        OtpCodeGenerated::dispatch($channel, $email, $code, $language);
    }

    private function verifyAndConsumeOtp(string $channel, string $email, string $code): bool
    {
        $identifierHash = hash('sha256', "{$channel}:{$email}");

        $otp = OtpCode::query()
            ->where('identifier_hash', $identifierHash)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if ($otp === null || $otp->attempts >= 5 || !Hash::check($code, $otp->code_hash)) {
            $otp?->increment('attempts');

            return false;
        }

        $otp->update(['consumed_at' => now()]);

        return true;
    }

    /** @return array{email: string, user: ?User}|null */
    private function resolveEmailDestination(mixed $emailInput, mixed $usernameInput, bool $mustExistForUsername): ?array
    {
        if (is_string($emailInput) && trim($emailInput) !== '') {
            $email = strtolower(trim($emailInput));

            return [
                'email' => $email,
                'user' => User::query()->where('email', $email)->first(),
            ];
        }

        if (is_string($usernameInput) && trim($usernameInput) !== '') {
            $username = strtolower(trim($usernameInput));
            $user = User::query()->where('username', $username)->first();
            if ($user === null || $user->email === null) {
                return $mustExistForUsername ? null : null;
            }

            return [
                'email' => strtolower($user->email),
                'user' => $user,
            ];
        }

        return null;
    }

    private function findUserByEmailOrUsername(mixed $emailInput, mixed $usernameInput): ?User
    {
        if (is_string($emailInput) && trim($emailInput) !== '') {
            return User::query()->where('email', strtolower(trim($emailInput)))->first();
        }
        if (is_string($usernameInput) && trim($usernameInput) !== '') {
            return User::query()->where('username', strtolower(trim($usernameInput)))->first();
        }

        return null;
    }

    private static function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) !== 2) {
            return '***';
        }
        [$local, $domain] = $parts;
        $visible = substr($local, 0, min(2, strlen($local)));

        return "{$visible}***@{$domain}";
    }
}
