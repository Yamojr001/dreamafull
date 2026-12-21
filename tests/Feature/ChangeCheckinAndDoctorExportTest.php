<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\OtpCodeGenerated;
use App\Models\Alert;
use App\Models\ChangeEvent;
use App\Models\Doctor;
use App\Models\Screening;
use App\Models\Share;
use App\Models\User;
use Database\Seeders\DreamaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ChangeCheckinAndDoctorExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DreamaSeeder::class);
    }

    public function test_extreme_glucose_still_alerts_even_with_every_context_chip_set(): void
    {
        $user = User::factory()->create(['gender' => 'male', 'context_survey_consented_at' => now()]);
        Sanctum::actingAs($user);

        // Monitoring glucose log 310 mg/dL with ALL context chips set must STILL flag very_high & create alert
        $res = $this->postJson('/v1/glucose-logs', [
            'value' => 310,
            'unit' => 'mgdl',
            'context' => 'fasting',
            'reading_source' => 'meter',
            'context_chips' => ['new_meter', 'not_fasted', 'ill_today', 'stressed', 'travelled'],
            'logged_at' => now()->toIso8601String(),
        ]);

        $res->assertCreated()
            ->assertJsonPath('data.flagged', 'very_high');

        $this->assertTrue(Alert::query()->where('source_type', 'glucose_log')->where('type', 'severe_hyperglycemia')->exists());
        // Explained by chip + alert active -> must NOT create a pending change check-in
        $this->assertSame(0, ChangeEvent::query()->where('user_id', $user->id)->count());

        // Screening with glucose 62 mg/dL and all chips still returns hypoglycemia alert
        $scr = $this->postJson('/v1/screenings', [
            'diagnosed' => false,
            'emergency_symptoms' => false,
            'age_years' => 35,
            'sex' => 'male',
            'glucose_value' => 62,
            'glucose_unit' => 'mgdl',
            'fasted_8h' => true,
            'context_chips' => ['new_meter', 'not_fasted', 'ill_today', 'stressed', 'travelled'],
        ]);

        $scr->assertCreated()
            ->assertJsonPath('data.result.kind', 'alert')
            ->assertJsonPath('data.result.alert_type', 'hypoglycemia');
    }

    public function test_change_checkin_trigger_survey_never_alters_screening_and_builds_insights_and_pdf(): void
    {
        $user = User::factory()->create([
            'gender' => 'male',
            'state' => 'Kano',
            'context_survey_consented_at' => now(),
            'checkins_enabled' => true,
        ]);
        Sanctum::actingAs($user);

        // Save baseline screening
        $s1 = $this->postJson('/v1/screenings', [
            'diagnosed' => false,
            'emergency_symptoms' => false,
            'age_years' => 45,
            'sex' => 'male',
            'height_cm' => 175,
            'weight_kg' => 78,
            'glucose_value' => 98,
            'glucose_unit' => 'mgdl',
            'fasted_8h' => true,
            'lab_date' => now()->subDays(12)->toDateString(),
            'reading_source' => 'laboratory',
        ])->assertCreated();

        $s1Id = $s1->json('data.reference_id');
        $originalTier = $s1->json('data.result.tier');
        $originalScore = $s1->json('data.result.score');

        // Backdate baseline screening by 12 days so second glucose reading triggers a change check-in
        Screening::query()->where('reference_id', $s1Id)->update(['created_at' => now()->subDays(12)]);

        // Log second fasting reading via glucose logs (98 -> 142 within 10 days)
        $this->postJson('/v1/glucose-logs', [
            'value' => 98,
            'unit' => 'mgdl',
            'context' => 'fasting',
            'reading_source' => 'meter',
            'logged_at' => now()->subDays(10)->toIso8601String(),
        ])->assertCreated();

        $this->postJson('/v1/glucose-logs', [
            'value' => 142,
            'unit' => 'mgdl',
            'context' => 'fasting',
            'reading_source' => 'meter',
            'logged_at' => now()->toIso8601String(),
        ])->assertCreated();

        $pending = $this->getJson('/v1/change-events/pending')
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.label', 'needs_attention');

        $eventId = (int) $pending->json('data.id');

        // Snooze once works
        $this->postJson("/v1/change-events/{$eventId}/snooze")
            ->assertOk()
            ->assertJsonPath('status', 'snoozed');

        // Respond to survey (includes male trying to pass new_pregnancy -> stripped!)
        $resp = $this->postJson("/v1/change-events/{$eventId}/respond", [
            'answers' => [
                'when_started' => 'this_week',
                'expected' => 'no',
                'medication' => ['started_new'],
                'health_stress' => ['recent_illness_or_infection', 'new_pregnancy'],
                'feeling' => 'worse',
            ],
            'note' => 'Started blood pressure tablets on Tuesday.',
            'response_seconds' => 42,
        ]);

        $resp->assertOk()
            ->assertJsonPath('closing_message_key', 'medication_change_reported')
            ->assertJsonPath('event.status', 'answered');

        // Verify note is encrypted at rest and new_pregnancy stripped for male
        $rawRow = DB::table('change_responses')->where('change_event_id', $eventId)->first();
        $this->assertNotNull($rawRow);
        $this->assertStringNotContainsString('Started blood pressure tablets', (string) $rawRow->note);
        $this->assertNotContains('new_pregnancy', $resp->json('event.reported_factors'));

        // Verify saved screening score/tier were NEVER mutated
        $reloaded = Screening::query()->where('reference_id', $s1Id)->firstOrFail();
        $this->assertSame($originalTier, $reloaded->tier);
        $this->assertSame($originalScore, $reloaded->result['score']);

        // Self-started life event
        $this->postJson('/v1/life-events', [
            'category' => 'food_drink',
            'key' => 'fasting_ramadan',
            'started_on' => now()->subDays(5)->toDateString(),
            'note' => 'Ramadan started',
        ])->assertCreated();

        // Patient insights & PDF report
        $this->getJson('/v1/insights')
            ->assertOk()
            ->assertJsonPath('pattern_disclaimer', 'This shows what was happening at the same time. It does not prove a cause.')
            ->assertJsonCount(1, 'life_events')
            ->assertJsonCount(1, 'change_cards');

        $pdf = $this->get('/v1/me/report');
        $pdf->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-1.4', (string) $pdf->getContent());
        $this->assertStringContainsString('Patient-reported screening data. Not a diagnosis.', (string) $pdf->getContent());
    }

    public function test_doctor_verification_share_redemption_scoped_exports_revocation_and_audit_log(): void
    {
        Storage::fake('local');
        Mail::fake();

        // 1. Register new doctor -> blocked from login while pending
        $reg = $this->postJson('/v1/doctor/register', [
            'name' => 'Dr. Ibrahim Musa',
            'registration_number' => 'MDCN/2026/99881',
            'clinic' => 'Lagos University Teaching Hospital',
            'phone' => '+2348011122233',
            'email' => 'dr.musa@example.com',
            'password' => 'DoctorPass#2026!',
        ])->assertCreated();

        $doctorId = (int) $reg->json('doctor_id');

        $this->postJson('/v1/auth/login', [
            'email' => 'dr.musa@example.com',
            'password' => 'DoctorPass#2026!',
        ])->assertForbidden();

        // 2. Clinician admin verifies the doctor
        $clinician = User::query()->where('email', 'clinician@dreama.ng')->firstOrFail();
        Sanctum::actingAs($clinician);
        $this->postJson("/v1/admin/doctors/{$doctorId}/verify", ['status' => 'verified'])
            ->assertOk()
            ->assertJsonPath('status', 'verified');

        // 3. Verified doctor logs in with Password + Email OTP 2FA
        $capturedOtp = null;
        Event::listen(OtpCodeGenerated::class, function (OtpCodeGenerated $ev) use (&$capturedOtp): void {
            $capturedOtp = $ev->plainCode;
        });

        $this->postJson('/v1/auth/login', [
            'email' => 'dr.musa@example.com',
            'password' => 'DoctorPass#2026!',
        ])->assertOk()->assertJsonPath('requires_two_factor', true);

        $this->assertNotNull($capturedOtp);
        $login = $this->postJson('/v1/auth/login', [
            'email' => 'dr.musa@example.com',
            'password' => 'DoctorPass#2026!',
            'otp_code' => $capturedOtp,
        ])->assertOk()->assertJsonPath('requires_two_factor', false);
        $docToken = (string) $login->json('token');

        // 4. Patient creates a share (notes OFF, allow_export ON)
        $patient = User::factory()->create(['gender' => 'female', 'context_survey_consented_at' => now()]);
        $ev = ChangeEvent::query()->create([
            'reference_id' => 'CH-DOC00001',
            'user_id' => $patient->id,
            'signals' => [['name' => 'fasting_glucose', 'direction' => 'rise', 'from_value' => 98, 'to_value' => 142, 'from_date' => '2027-03-02', 'to_date' => '2027-03-21']],
            'label' => 'needs_attention',
            'status' => 'answered',
        ]);
        $ev->response()->create([
            'answers' => ['health_stress' => ['poor_sleep']],
            'note' => 'PRIVATE_SECRET_NOTE_DO_NOT_LEAK',
            'closing_message_key' => 'default_added_to_history',
            'factor_keys' => ['poor_sleep'],
            'answered_at' => now(),
        ]);

        Sanctum::actingAs($patient);
        $createdShare = $this->postJson('/v1/shares', [
            'scope' => ['results' => true, 'readings' => true, 'checkins' => true, 'ogtt' => false, 'notes' => false],
            'duration_days' => 30,
            'allow_export' => true,
            'notify_big_changes' => true,
        ])->assertCreated();

        $code = (string) $createdShare->json('code');
        $shareId = (int) $createdShare->json('share.id');

        // 5. Doctor redeems code ONCE (second redemption fails)
        $this->app['auth']->forgetGuards();
        $this->withToken($docToken)->postJson('/v1/doctor/redeem', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('redeemed', true);

        $this->withToken($docToken)->postJson('/v1/doctor/redeem', ['code' => $code])
            ->assertStatus(422);

        // 6. Doctor views record -> notes are hidden because scope.notes == false
        $record = $this->withToken($docToken)->getJson("/v1/doctor/patients/{$shareId}/record")
            ->assertOk()
            ->assertJsonPath('non_emergency_notice', 'This portal is not an emergency service.')
            ->assertJsonPath('change_checkins.0.note', null);

        $this->assertStringNotContainsString('PRIVATE_SECRET_NOTE_DO_NOT_LEAK', (string) $record->getContent());

        // 7. Doctor exports PDF and CSV -> watermarked, zero secret notes
        $pdfRes = $this->withToken($docToken)->postJson("/v1/doctor/patients/{$shareId}/export", ['format' => 'pdf']);
        $pdfRes->assertOk();
        $this->assertStringStartsWith('%PDF-1.4', (string) $pdfRes->getContent());
        $this->assertStringContainsString('MDCN/2026/99881', (string) $pdfRes->getContent());
        $this->assertStringNotContainsString('PRIVATE_SECRET_NOTE_DO_NOT_LEAK', (string) $pdfRes->getContent());

        $csvRes = $this->withToken($docToken)->postJson("/v1/doctor/patients/{$shareId}/export", ['format' => 'csv']);
        $csvRes->assertOk();
        $this->assertStringContainsString('Patient-reported screening data. Not a diagnosis.', (string) $csvRes->getContent());
        $this->assertStringNotContainsString('PRIVATE_SECRET_NOTE_DO_NOT_LEAK', (string) $csvRes->getContent());

        // 8. Export blocked when allow_export is false
        Share::query()->whereKey($shareId)->update(['allow_export' => false]);
        $this->withToken($docToken)->postJson("/v1/doctor/patients/{$shareId}/export", ['format' => 'pdf'])
            ->assertForbidden();

        // 9. Patient sees every view & export in share activity log, then revokes immediately
        Sanctum::actingAs($patient);
        $activity = $this->getJson("/v1/shares/{$shareId}/activity")->assertOk();
        $actions = collect($activity->json('data'))->pluck('action')->all();
        $this->assertContains('view', $actions);
        $this->assertContains('export_pdf', $actions);
        $this->assertContains('export_csv', $actions);

        $this->deleteJson("/v1/shares/{$shareId}")->assertOk()->assertJsonPath('revoked', true);

        // 10. Revoked share blocks doctor view immediately
        $this->app['auth']->forgetGuards();
        $this->withToken($docToken)->getJson("/v1/doctor/patients/{$shareId}/record")->assertForbidden();
    }

    public function test_admin_changes_small_cell_rule_and_role_isolation(): void
    {
        // Create 3 events in Sokoto (under small_cell_min = 10 -> MUST be suppressed)
        for ($i = 0; $i < 3; $i++) {
            $u = User::factory()->create(['state' => 'Sokoto']);
            $ev = ChangeEvent::query()->create([
                'reference_id' => 'CH-SOK' . $i,
                'user_id' => $u->id,
                'state' => 'Sokoto',
                'age_band' => '35 to 44',
                'signals' => [['name' => 'fasting_glucose', 'direction' => 'rise', 'from_value' => 98, 'to_value' => 140]],
                'label' => 'needs_attention',
                'status' => 'answered',
            ]);
            $ev->response()->create([
                'answers' => ['health_stress' => ['poor_sleep']],
                'note' => 'SENSITIVE_FREE_TEXT_NEVER_IN_ADMIN',
                'closing_message_key' => 'default_added_to_history',
                'factor_keys' => ['poor_sleep'],
                'answered_at' => now(),
            ]);
        }

        // Support is completely blocked
        $support = User::query()->where('email', 'support@dreama.ng')->firstOrFail();
        Sanctum::actingAs($support);
        $this->getJson('/v1/admin/changes/overview')->assertForbidden();

        // Analyst sees aggregates ONLY: zero deidentified_events, zero reference IDs, zero free text, and Sokoto suppressed
        $analyst = User::query()->where('email', 'analyst@dreama.ng')->firstOrFail();
        Sanctum::actingAs($analyst);
        $analystRes = $this->getJson('/v1/admin/changes/overview')->assertOk();
        $this->assertArrayNotHasKey('deidentified_events', $analystRes->json());
        $this->assertStringNotContainsString('CH-SOK0', (string) $analystRes->getContent());
        $this->assertStringNotContainsString('SENSITIVE_FREE_TEXT_NEVER_IN_ADMIN', (string) $analystRes->getContent());
        $sokoto = collect($analystRes->json('by_state'))->firstWhere('state', 'Sokoto');
        $this->assertNotNull($sokoto);
        $this->assertTrue($sokoto['suppressed']);
        $this->assertNull($sokoto['triggered']);
        $this->assertSame('Fewer than 10', $sokoto['display']);

        // Clinician sees deidentified_events with reference IDs, still ZERO free text
        $clinician = User::query()->where('email', 'clinician@dreama.ng')->firstOrFail();
        Sanctum::actingAs($clinician);
        $clinRes = $this->getJson('/v1/admin/changes/overview')->assertOk();
        $this->assertNotEmpty($clinRes->json('deidentified_events'));
        $this->assertStringNotContainsString('SENSITIVE_FREE_TEXT_NEVER_IN_ADMIN', (string) $clinRes->getContent());
    }
}
