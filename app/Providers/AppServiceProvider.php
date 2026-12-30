<?php

namespace App\Providers;

use App\Domain\Erp\Access;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Access::register();
        Paginator::defaultView('erp.pagination');
        RateLimiter::for('login', fn (Request $request): array => [
            Limit::perMinute(8)->by('ip:'.$request->ip()),
            Limit::perMinute(5)->by('email:'.strtolower((string) $request->input('email'))),
        ]);
        RateLimiter::for('login-totp', fn (Request $request): array => [
            Limit::perMinute(5)->by('totp-user:'.$request->session()->get('erp_totp.user', 'none')),
            Limit::perMinute(10)->by('totp-ip:'.$request->ip()),
        ]);
    }
}
