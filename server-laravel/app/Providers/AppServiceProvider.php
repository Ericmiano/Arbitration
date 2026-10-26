<?php

namespace App\Providers;

use App\Contracts\DocumentScanner;
use App\Services\ClamAvScanner;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(DocumentScanner::class, ClamAvScanner::class);
    }

    public function boot(): void
    {
        // Named, environment-aware rate limiters - matches the Node API's
        // own pattern of relaxing limits under test, since PHPUnit runs many
        // test methods against one shared in-memory rate-limit store within
        // a single process, and a real limit would make later tests in the
        // same file fail for hitting a budget earlier tests already used.
        RateLimiter::for('login', function ($request) {
            return app()->environment('testing')
                ? Limit::none()
                : Limit::perMinutes(15, 10)->by($request->ip());
        });

        RateLimiter::for('password-reset', function ($request) {
            return app()->environment('testing')
                ? Limit::none()
                : Limit::perMinutes(15, 5)->by($request->ip());
        });

        // General budget for the authenticated API - an account (not just
        // an IP, which a compromised account doesn't need to rotate) can't
        // automate unbounded reads/writes. Generous enough for normal
        // browsing (search, polling notifications) not to be felt
        // (AAK Arbitration System Audit, A-13).
        RateLimiter::for('api', function ($request) {
            return app()->environment('testing')
                ? Limit::none()
                : Limit::perMinute(300)->by($request->user()?->id ?? $request->ip());
        });

        // Tighter budget for the two genuinely expensive action classes:
        // uploads (storage + a queued scan per file) and exports (a full
        // table scan/streamed response).
        RateLimiter::for('uploads', function ($request) {
            return app()->environment('testing')
                ? Limit::none()
                : Limit::perMinute(20)->by($request->user()?->id ?? $request->ip());
        });

        RateLimiter::for('exports', function ($request) {
            return app()->environment('testing')
                ? Limit::none()
                : Limit::perMinute(10)->by($request->user()?->id ?? $request->ip());
        });
    }
}
