<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\DoctorWeeklyAvailability;
use App\Models\User;
use Illuminate\Database\Seeder;

class DoctorWeeklyAvailabilitySeeder extends Seeder
{
    public function run(): void
    {
        if (!app()->environment(['local', 'testing'])) {
            return;
        }

        $doctor = User::query()
            ->where('email', 'doctor@appointments.test')
            ->where('role', UserRole::Doctor)
            ->firstOrFail();
        $demoSchedule = DoctorWeeklyAvailability::factory()->for($doctor, 'doctor')->make();

        $doctor->weeklyAvailability()->firstOrCreate([], $demoSchedule->only([
            'timezone',
            'slot_duration_minutes',
            'days',
        ]));
    }
}
