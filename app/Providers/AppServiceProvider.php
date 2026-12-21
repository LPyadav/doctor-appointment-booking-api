<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RateLimiter::for('appointment-booking', static fn (Request $request): Limit =>
            Limit::perMinute(max(1, (int) config('appointments.booking_requests_per_minute')))
                ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('login', static function (Request $request): array {
            $limits = [Limit::perMinute(10)->by('ip:'.($request->ip() ?? 'unknown'))];
            $email = $request->input('email');

            if (is_string($email) && trim($email) !== '') {
                $limits[] = Limit::perMinute(10)->by('account:'.hash('sha256', Str::lower(trim($email))));
            }

            return $limits;
        });
    }
}
