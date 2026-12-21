<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Screening;
use App\Models\User;
use Database\Seeders\DreamaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ScreeningAndSyncApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DreamaSeeder::class);
    }

    public function test_screening_encrypts_answers_at_rest_and_enforces_validation_and_ownership(): void
    {
        $user = User::factory()->create(['state' => 'Lagos', 'lga' => 'Ikeja']);
        $otherUser = User::factory()->create();
        Sanctum::actingAs($user);

        // Implausible glucose (1.0 mmol/L = 18 mg/dL < 20) rejected
        $this->postJson('/v1/screenings', [
            'diagnosed' => false,
            'emergency_symptoms' => false,
            'age_years' => 35,
            'sex' => 'female',
            'glucose_value' => 1.0,
            'glucose_unit' => 'mmol',
        ])->assertStatus(422)->assertJsonValidationErrors(['glucose_value']);

        // Under-18 rejected
        $this->postJson('/v1/screenings', [
            'diagnosed' => false,
            'emergency_symptoms' => false,
            'age_years' => 17,
            'sex' => 'male',
        ])->assertStatus(422)->assertJsonValidationErrors(['age_years']);

        // Valid screening with sudden onset + 2 classic symptoms -> Very High
        $resp = $this->postJson('/v1/screenings', [
            'diagnosed' => false,
            'emergency_symptoms' => false,
            'age_years' => 42,
            'sex' => 'female',
            'prior_high_glucose' => 'no',
            'classic_symptoms' => ['hunger', 'thirst'],
            'supporting_symptoms' => [],
            'sudden_onset' => true,
        ])->assertCreated()
            ->assertJsonPath('data.result.kind', 'result')
            ->assertJsonPath('data.result.tier', 'Very High')
            ->assertJsonPath('data.result.next_step_key', 'see_doctor_24_48h');

        $refId = (string) $resp->json('data.reference_id');

        // Verify raw DB column is encrypted ciphertext (not plaintext JSON)
        $rawRow = DB::table('screenings')->where('reference_id', $refId)->first();
        $this->assertNotNull($rawRow);
        $this->assertStringNotContainsString('hunger', (string) $rawRow->answers);
        $this->assertSame('Lagos', $rawRow->state);
        $this->assertSame('35 to 44', $rawRow->age_band);

        // Decrypted via Eloquent works cleanly
        $model = Screening::query()->where('reference_id', $refId)->firstOrFail();
        $this->assertSame(['hunger', 'thirst'], $model->answers['classic_symptoms']);

        // Another user cannot read this screening
        Sanctum::actingAs($otherUser);
        $this->getJson("/v1/screenings/{$refId}")->assertForbidden();
    }

    public function test_pregnancy_referral_and_emergency_alert_creation(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/v1/screenings', [
            'diagnosed' => false,
            'emergency_symptoms' => false,
            'age_years' => 28,
            'sex' => 'female',
            'pregnant_now' => true,
        ])->assertCreated()
            ->assertJsonPath('data.result.kind', 'referral')
            ->assertJsonPath('data.result.reason', 'pregnancy')
            ->assertJsonPath('data.result.score', null);

        $this->postJson('/v1/screenings', [
            'diagnosed' => false,
            'emergency_symptoms' => true,
            'age_years' => 28,
            'sex' => 'female',
            'pregnant_now' => true,
        ])->assertCreated()
            ->assertJsonPath('data.result.kind', 'alert')
            ->assertJsonPath('data.result.alert_type', 'emergency');

        $this->assertSame(1, Alert::query()->where('type', 'emergency')->count());
    }

    public function test_offline_sync_recomputes_and_flags_provisional_mismatch_idempotently(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $uuid = (string) Str::uuid();
        $payload = [
            'items' => [[
                'client_uuid' => $uuid,
                'client_recorded_at' => '2027-01-15T09:00:00Z',
                'answers' => [
                    'diagnosed' => false,
                    'emergency_symptoms' => false,
                    'prior_high_glucose' => 'yes',
                ],
                // Simulated drifted device result claiming Low / 20 when server computes Very High / 100
                'device_result' => [
                    'kind' => 'result',
                    'tier' => 'Low',
                    'score' => 20.0,
                ],
            ]],
        ];

        $this->postJson('/v1/screenings/sync', $payload)
            ->assertOk()
            ->assertJsonPath('results.0.changed', true)
            ->assertJsonPath('results.0.previous_tier', 'Low')
            ->assertJsonPath('results.0.record.result.tier', 'Very High')
            ->assertJsonPath('results.0.record.provisional_mismatch', true);

        // Worked Example A (DRID v2 locked spec: integer score 95, Very High, Medium)
        $this->postJson('/v1/screenings', [
            'diagnosed' => false,
            'emergency_symptoms' => false,
            'age_years' => 50,
            'sex' => 'male',
            'height_cm' => 170,
            'weight_kg' => 89.6,
            'family_history' => 'parent_or_sibling',
            'systolic' => 135,
            'diastolic' => 85,
            'on_bp_medication' => false,
            'activity_band' => 'under_60',
            'classic_symptoms' => [],
            'supporting_symptoms' => [],
        ])->assertCreated()
            ->assertJsonPath('data.result.score', 95)
            ->assertJsonPath('data.result.tier', 'Very High')
            ->assertJsonPath('data.result.confidence', 'Medium');

        // Re-sending same client_uuid is idempotent (no duplicate row)
        $this->postJson('/v1/screenings/sync', $payload)->assertOk();
        $this->assertSame(1, Screening::query()->where('client_uuid', $uuid)->count());
    }
}
