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
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // The staff schedule feed polled by the owner's office: 60 calls an hour per key.
        // It runs after the key check, so only a valid key reaches this bucket.
        RateLimiter::for('schedule-feed', function (Request $request) {
            return Limit::perHour(60)->by('schedule-feed:' . hash('sha256', (string) $request->header('X-SCHEDULE-FEED-KEY')));
        });

        // The office PC biometrics agent: 300 calls an hour per key (a poll a minute posts its
        // punches and a heartbeat). It runs after the key check, so only a valid key reaches it.
        RateLimiter::for('biometrics-feed', function (Request $request) {
            return Limit::perHour(300)->by('biometrics-feed:' . hash('sha256', (string) $request->header('X-BIOMETRICS-FEED-KEY')));
        });

        // The payroll cost feed read by the owner's profit page: 60 calls an hour per key.
        // It runs after the key check, so only a valid key reaches this bucket.
        RateLimiter::for('payroll-cost-feed', function (Request $request) {
            return Limit::perHour(60)->by('payroll-cost-feed:' . hash('sha256', (string) $request->header('X-PAYROLL-COST-KEY')));
        });

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
