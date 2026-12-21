<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\OgttTest;
use App\Models\Screening;
use App\Policies\OgttTestPolicy;
use App\Policies\ScreeningPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        // MariaDB 10.4 utf8mb4 index key safety
        Schema::defaultStringLength(191);

        Gate::policy(Screening::class, ScreeningPolicy::class);
        Gate::policy(OgttTest::class, OgttTestPolicy::class);

        RateLimiter::for('otp', function (Request $request): Limit {
            $id = (string) ($request->input('phone') ?? $request->input('email') ?? $request->ip());

            return Limit::perMinutes(15, 5)->by('otp:' . sha1(strtolower($id)));
        });

        RateLimiter::for('login', function (Request $request): Limit {
            $id = (string) ($request->input('email') ?? $request->ip());

            return Limit::perMinutes(15, 10)->by('login:' . sha1(strtolower($id)));
        });
    }
}
