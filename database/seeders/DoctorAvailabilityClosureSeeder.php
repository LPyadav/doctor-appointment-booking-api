<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\DoctorAvailabilityClosureService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

class DoctorAvailabilityClosureSeeder extends Seeder
{
    public function run(DoctorAvailabilityClosureService $closures): void
    {
        if (!app()->environment(['local', 'testing'])) {
            return;
        }

        $doctor = User::query()
            ->where('email', 'doctor@appointments.test')
            ->where('role', UserRole::Doctor)
            ->firstOrFail();
        $timezone = $doctor->weeklyAvailability()->value('timezone') ?? 'UTC';

        $closures->closeDate($doctor, CarbonImmutable::now($timezone)->addWeek()->toDateString());
    }
}
