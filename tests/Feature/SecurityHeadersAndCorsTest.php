<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DreamaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SecurityHeadersAndCorsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DreamaSeeder::class);
    }

    public function test_api_responses_include_security_headers_and_no_store_when_authenticated(): void
    {
        $publicRes = $this->getJson('/v1/rules/current');
        $publicRes->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $user = User::query()->create([
            'email' => 'sec-check@example.com',
            'language' => 'en',
            'status' => 'active',
        ]);
        $token = $user->createToken('test')->plainTextToken;

        $authRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/v1/me');

        $authRes->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');
        $this->assertStringContainsString('no-store', (string) $authRes->headers->get('Cache-Control'));
    }

    public function test_cors_preflight_allows_configured_web_origin_and_blocks_unknown_origin(): void
    {
        $allowed = $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'Authorization, Content-Type',
        ])->options('/v1/screenings');

        $allowed->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173');

        $blocked = $this->withHeaders([
            'Origin' => 'https://untrusted.example.org',
            'Access-Control-Request-Method' => 'POST',
        ])->options('/v1/screenings');

        $this->assertNull($blocked->headers->get('Access-Control-Allow-Origin'));
    }
}
