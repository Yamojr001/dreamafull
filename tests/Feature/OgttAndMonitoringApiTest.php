<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendOgttReminderJob;
use App\Models\Alert;
use App\Models\User;
use Database\Seeders\DreamaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class OgttAndMonitoringApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DreamaSeeder::class);
    }

    public function test_ogtt_full_lifecycle_late_reading_meter_note_and_diagnostic_override(): void
    {
        Queue::fake();
        $user = User::factory()->create(['state' => 'Kano']);
        Sanctum::actingAs($user);

        // Pregnant user blocked at eligibility O1
        $this->postJson('/v1/ogtt', [
            'pregnant' => true,
            'diagnosed' => false,
            'unwell_today' => false,
            'prep_confirmed' => true,
        ])->assertStatus(422);

        // Eligible start
        $start = $this->postJson('/v1/ogtt', [
            'pregnant' => false,
            'diagnosed' => false,
            'unwell_today' => false,
            'prep_confirmed' => true,
        ])->assertCreated();
        $ref = (string) $start->json('data.reference_id');

        // Safe baseline (5.5 mmol/L = 99 mg/dL, normal)
        $this->patchJson("/v1/ogtt/{$ref}/baseline", [
            'baseline_value' => 5.5,
            'baseline_unit' => 'mmol',
            'baseline_source' => 'meter',
            'baseline_time' => '2026-12-20T08:00:00Z',
        ])->assertOk()
            ->assertJsonPath('data.status', 'baseline_logged')
            ->assertJsonPath('data.baseline_mgdl', 99);

        // Drink started dispatches delayed 2h reminder job
        $this->patchJson("/v1/ogtt/{$ref}/drink-started", [
            'drink_started_at' => '2026-12-20T08:05:00Z',
        ])->assertOk()->assertJsonPath('data.status', 'waiting');

        Queue::assertPushed(SendOgttReminderJob::class);

        // Second reading 135 minutes later (late = true) at 210 mg/dL (diabetes range)
        $this->patchJson("/v1/ogtt/{$ref}/second-reading", [
            'second_value' => 210,
            'second_unit' => 'mgdl',
            'second_source' => 'laboratory',
            'second_time' => '2026-12-20T10:20:00Z',
        ])->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.overall_category', 'diabetes')
            ->assertJsonPath('data.late', true)
            ->assertJsonPath('data.meter_sourced', true)
            ->assertJsonPath('data.indicative_note_key', 'ogtt.indicative_only');

        // Completed diabetes-range OGTT automatically feeds diagnostic override into next screening!
        $this->postJson('/v1/screenings', [
            'diagnosed' => false,
            'emergency_symptoms' => false,
            'prior_high_glucose' => 'no',
        ])->assertCreated()
            ->assertJsonPath('data.result.tier', 'High')
            ->assertJsonPath('data.result.reasons.0', 'diagnostic_range');
    }

    public function test_ogtt_baseline_below_70_stops_before_drink_and_logs_alert(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $ref = (string) $this->postJson('/v1/ogtt', [
            'pregnant' => false,
            'diagnosed' => false,
            'unwell_today' => false,
            'prep_confirmed' => true,
        ])->assertCreated()->json('data.reference_id');

        $this->patchJson("/v1/ogtt/{$ref}/baseline", [
            'baseline_value' => 65,
            'baseline_unit' => 'mgdl',
            'baseline_source' => 'laboratory',
            'baseline_time' => '2026-12-20T08:00:00Z',
        ])->assertOk()
            ->assertJsonPath('data.status', 'stopped')
            ->assertJsonPath('data.stop_alert_type', 'hypoglycemia');

        $this->assertSame(1, Alert::query()->where('source_type', 'ogtt')->where('type', 'hypoglycemia')->count());
    }

    public function test_monitoring_glucose_logs_flag_extreme_readings_and_create_alert(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/v1/glucose-logs', [
            'value' => 16.0, // 288 mg/dL -> very_high
            'unit' => 'mmol',
            'context' => 'random',
            'logged_at' => now()->subMinute()->toIso8601String(),
        ])->assertCreated()
            ->assertJsonPath('data.value_mgdl', 288)
            ->assertJsonPath('data.flagged', 'very_high');

        $this->assertSame(1, Alert::query()->where('source_type', 'glucose_log')->where('type', 'severe_hyperglycemia')->count());
    }
}
