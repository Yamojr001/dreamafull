<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\OtpCodeGenerated;
use App\Mail\OtpCodeMail;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\TotpVerifier;
use Database\Seeders\DreamaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class AuthAndDataRightsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DreamaSeeder::class);
    }

    public function test_member_email_otp_signup_consent_profile_export_and_ndpr_delete(): void
    {
        Mail::fake();
        $capturedCode = null;
        Event::listen(OtpCodeGenerated::class, function (OtpCodeGenerated $event) use (&$capturedCode): void {
            $capturedCode = $event->plainCode;
        });

        // Phone-only OTP request is rejected (email OTP only)
        $this->postJson('/v1/auth/request-otp', [
            'phone' => '+2348031234567',
            'language' => 'ha',
        ])->assertStatus(422)->assertJsonValidationErrors(['email']);

        $this->postJson('/v1/auth/request-otp', [
            'email' => 'amina.yusuf@example.com',
            'language' => 'ha',
        ])->assertOk()->assertJsonPath('sent', true);

        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $capturedCode);
        Mail::assertSent(OtpCodeMail::class, function (OtpCodeMail $mail) use ($capturedCode): bool {
            return $mail->hasTo('amina.yusuf@example.com')
                && $mail->code === $capturedCode
                && $mail->language === 'ha';
        });

        $verify = $this->postJson('/v1/auth/verify-otp', [
            'email' => 'amina.yusuf@example.com',
            'code' => $capturedCode,
            'language' => 'ha',
        ])->assertOk()->assertJsonPath('requires_two_factor', false);

        $token = (string) $verify->json('token');
        $headers = ['Authorization' => "Bearer {$token}"];

        // Record consent
        $this->postJson('/v1/consents', [
            'policy_version' => '2026-12-v1',
            'accepted' => true,
        ], $headers)->assertCreated()->assertJsonPath('policy_version', '2026-12-v1');

        // Update analytics-only location (state/lga)
        $this->patchJson('/v1/me', [
            'name' => 'Amina Yusuf',
            'state' => 'Kano',
            'lga' => 'Nasarawa',
        ], $headers)->assertOk()->assertJsonPath('data.state', 'Kano');

        // Export data (NDPR portability)
        $this->getJson('/v1/me/export', $headers)
            ->assertOk()
            ->assertJsonPath('profile.state', 'Kano')
            ->assertJsonCount(1, 'consents');

        // Request deletion (NDPR right to erasure; sync queue in tests executes immediately)
        $this->deleteJson('/v1/me', [], $headers)->assertStatus(202);
        $this->assertDatabaseMissing('users', ['email' => 'amina.yusuf@example.com']);
    }

    public function test_staff_two_step_signin_requires_totp_or_backup_code_and_writes_audit_log(): void
    {
        $clinician = User::query()->where('email', 'clinician@dreama.ng')->firstOrFail();

        // Step 1: password only -> requires_two_factor = true, no token
        $this->postJson('/v1/auth/login', [
            'email' => 'clinician@dreama.ng',
            'password' => 'DreamaStaff#2026!',
        ])->assertOk()
            ->assertJsonPath('requires_two_factor', true)
            ->assertJsonPath('token', null);

        // Wrong TOTP fails
        $this->postJson('/v1/auth/login', [
            'email' => 'clinician@dreama.ng',
            'password' => 'DreamaStaff#2026!',
            'totp_code' => '000000',
        ])->assertStatus(422);

        // Valid TOTP succeeds and logs audit event
        $validCode = TotpVerifier::codeAt((string) $clinician->two_factor_secret, time());
        $this->postJson('/v1/auth/login', [
            'email' => 'clinician@dreama.ng',
            'password' => 'DreamaStaff#2026!',
            'totp_code' => $validCode,
        ])->assertOk()
            ->assertJsonPath('requires_two_factor', false)
            ->assertJsonPath('user.roles.0', 'clinician');

        $this->assertTrue(AuditLog::query()->where('action', 'staff.signed_in')->where('staff_id', $clinician->id)->exists());
    }
}
