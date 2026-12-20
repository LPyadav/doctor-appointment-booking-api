<?php

declare(strict_types=1);

use App\Console\Commands\GenerateRollingDoctorSlots;
use App\Console\Commands\RetryBookingConfirmations;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(RetryBookingConfirmations::class)->everyMinute();
Schedule::command(GenerateRollingDoctorSlots::class)->hourly()->onOneServer()->withoutOverlapping(60);
Schedule::command('sanctum:prune-expired --hours=24')->daily()->onOneServer();
