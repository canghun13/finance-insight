<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('company-directory', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
        RateLimiter::for('financial-screener', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
        RateLimiter::for('watchlist-disclosures', fn (Request $request) => Limit::perMinute(30)->by((string) ($request->user()?->id ?? $request->ip())));
        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));
        RateLimiter::for('admin', fn (Request $request) => Limit::perMinute(60)->by((string) $request->user()->id));
        RateLimiter::for('account', fn (Request $request) => [
            Limit::perMinute(10)->by('user:'.$request->user()->id),
            Limit::perMinute(30)->by('ip:'.$request->ip()),
        ]);
        RateLimiter::for('login', function (Request $request) {
            $email = $request->input('email');
            $email = is_string($email) ? mb_strtolower(trim($email)) : '';

            return [
                Limit::perMinute(20)->by('ip:'.$request->ip()),
                Limit::perMinute(5)->by('account:'.hash('sha256', $email)),
            ];
        });
    }
}
