<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class RulesEndpointTest extends TestCase
{
    use RefreshDatabase;
    public function test_get_current_rules_returns_live_drid_ruleset(): void
    {
        $response = $this->getJson('/v1/rules/current');

        $response->assertOk()
            ->assertJsonPath('version', 'drid-2.0.0')
            ->assertJsonPath('ogtt.fasting_hours_min', 8)
            ->assertJsonPath('ogtt.fasting_hours_max', 14)
            ->assertJsonPath('plausibility.min_mgdl', 20)
            ->assertJsonPath('plausibility.max_mgdl', 600);
    }
}
