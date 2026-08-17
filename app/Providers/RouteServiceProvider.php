<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        // --- ENTERPRISE RATE LIMITER WITH WHITELIST ---
        RateLimiter::for('api', function (Request $request) {

            // 1. Fetch and clean the whitelist from the configuration (set in config/app.php)
            $whitelistString = config('app.rate_limit_whitelist', '');
            $whitelist = array_filter(array_map('trim', explode(',', $whitelistString)));

            // 2. JMeter / CI-CD Bypass check
            if (in_array($request->ip(), $whitelist)) {
                return Limit::none(); // Unlimited requests for load testing
            }

            // 3. Standard Enterprise Throttle (60 requests per minute)
            // It tracks authenticated users by their ID, and guests by their IP address.
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            // Split by role on 2026-08-17 (spec §4.3). Same middleware and same prefix as
            // api.php above, so no URL changes — each file just owns one role's routes and
            // becomes the natural place to hang role middleware in the permissions phase.
            foreach (['admin', 'accountant', 'student', 'secretary'] as $role) {
                Route::middleware('api')
                    ->prefix('api')
                    ->group(base_path("routes/{$role}.php"));
            }

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
