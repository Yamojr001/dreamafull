<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\RuleRepository;
use Database\Seeders\DreamaSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

final class AdminRbacAndRulePublishingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DreamaSeeder::class);
    }

    public function test_four_role_rbac_policy_matrix_and_pii_separation(): void
    {
        $member = User::factory()->create(['phone' => '+2348099999999', 'state' => 'Kano']);
        Sanctum::actingAs($member);
        $this->postJson('/v1/screenings', [
            'diagnosed' => false,
            'emergency_symptoms' => false,
            'prior_high_glucose' => 'no',
        ])->assertCreated();

        // Regular member blocked from all admin endpoints
        $this->getJson('/v1/admin/overview')->assertForbidden();
        $this->getJson('/v1/admin/screenings')->assertForbidden();

        // Analyst: allowed de-identified views & reports; FORBIDDEN users/alerts/audit-log/rules
        $analyst = User::query()->where('email', 'analyst@dreama.ng')->firstOrFail();
        Sanctum::actingAs($analyst);
        $this->getJson('/v1/admin/overview')->assertOk();
        $screenings = $this->getJson('/v1/admin/screenings')->assertOk()->json('data.0');
        $this->assertArrayHasKey('reference_id', $screenings);
        $this->assertArrayNotHasKey('user_id', $screenings);
        $this->assertArrayNotHasKey('phone', $screenings);
        $this->assertArrayNotHasKey('answers', $screenings);
        $this->getJson('/v1/admin/ogtt')->assertOk();
        $this->postJson('/v1/admin/reports', ['type' => 'screening_summary'])->assertStatus(202);
        $this->getJson('/v1/admin/users')->assertForbidden();
        $this->getJson('/v1/admin/alerts')->assertForbidden();
        $this->getJson('/v1/admin/audit-log')->assertForbidden();
        $this->getJson('/v1/admin/rules')->assertForbidden();

        // Support: allowed overview & users; FORBIDDEN health aggregates, alerts, rules, audit-log
        $support = User::query()->where('email', 'support@dreama.ng')->firstOrFail();
        Sanctum::actingAs($support);
        $this->getJson('/v1/admin/overview')->assertOk();
        $this->getJson('/v1/admin/users')->assertOk();
        $this->getJson('/v1/admin/screenings')->assertForbidden();
        $this->getJson('/v1/admin/ogtt')->assertForbidden();
        $this->getJson('/v1/admin/alerts')->assertForbidden();
        $this->getJson('/v1/admin/rules')->assertForbidden();
        $this->getJson('/v1/admin/audit-log')->assertForbidden();

        // Super admin: allowed audit-log & users; CANNOT approve/publish clinical rules
        $superAdmin = User::query()->where('email', 'superadmin@dreama.ng')->firstOrFail();
        Sanctum::actingAs($superAdmin);
        $this->getJson('/v1/admin/audit-log')->assertOk();
        $this->getJson('/v1/admin/users')->assertOk();
    }

    public function test_clinician_rule_version_workflow_runs_golden_tests_and_blocks_broken_rules(): void
    {
        $clinician = User::query()->where('email', 'clinician@dreama.ng')->firstOrFail();
        $superAdmin = User::query()->where('email', 'superadmin@dreama.ng')->firstOrFail();
        $baseRules = app(RuleRepository::class)->currentRaw();

        // Broken rules (corrupt low_mgdl threshold) MUST fail golden tests on submit
        $broken = $baseRules;
        $broken['version'] = 'drid-2.0.1-broken';
        $broken['alerts']['low_mgdl'] = 10.0;

        Sanctum::actingAs($clinician);
        $brokenId = (int) $this->postJson('/v1/admin/rules', [
            'version' => 'drid-2.0.1-broken',
            'rules' => $broken,
        ])->assertCreated()->json('id');

        $this->postJson("/v1/admin/rules/{$brokenId}/submit")->assertStatus(422);

        // Valid candidate rules pass golden tests -> approve -> publish
        $valid = $baseRules;
        $valid['version'] = 'drid-2.0.1';
        $validId = (int) $this->postJson('/v1/admin/rules', [
            'version' => 'drid-2.0.1',
            'rules' => $valid,
        ])->assertCreated()->json('id');

        $this->postJson("/v1/admin/rules/{$validId}/submit")
            ->assertOk()
            ->assertJsonPath('status', 'in_review')
            ->assertJsonPath('golden_test_report.passed', true);

        // Super admin cannot approve clinical rules
        Sanctum::actingAs($superAdmin);
        $this->postJson("/v1/admin/rules/{$validId}/approve")->assertForbidden();

        // Clinician approves and publishes -> GET /v1/rules/current now serves drid-2.0.1!
        Sanctum::actingAs($clinician);
        $this->postJson("/v1/admin/rules/{$validId}/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->postJson("/v1/admin/rules/{$validId}/publish")->assertOk()->assertJsonPath('status', 'live');

        $this->getJson('/v1/rules/current')->assertOk()->assertJsonPath('version', 'drid-2.0.1');
    }

    public function test_audit_log_is_strictly_append_only_at_model_and_database_trigger_layers(): void
    {
        $log = AuditLog::query()->create([
            'staff_id' => 1,
            'role' => 'super_admin',
            'action' => 'test.immutability',
            'target' => 'rule:1',
        ]);

        // Eloquent guard blocks update
        $modelUpdateBlocked = false;
        try {
            $log->update(['action' => 'tampered']);
        } catch (LogicException) {
            $modelUpdateBlocked = true;
        }
        $this->assertTrue($modelUpdateBlocked);

        // Raw DB trigger blocks direct SQL UPDATE
        $dbUpdateBlocked = false;
        try {
            DB::table('audit_logs')->where('id', $log->id)->update(['action' => 'tampered']);
        } catch (QueryException) {
            $dbUpdateBlocked = true;
        }
        $this->assertTrue($dbUpdateBlocked);

        // Raw DB trigger blocks direct SQL DELETE
        $dbDeleteBlocked = false;
        try {
            DB::table('audit_logs')->where('id', $log->id)->delete();
        } catch (QueryException) {
            $dbDeleteBlocked = true;
        }
        $this->assertTrue($dbDeleteBlocked);
    }
}
