<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DoctorAvailability;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DoctorAvailability> */
class DoctorAvailabilityFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        $startsAt = CarbonImmutable::tomorrow('UTC')->setTime(9, 0);

        return [
            'doctor_id' => User::factory()->doctor(),
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHours(2),
            'slot_duration_minutes' => 30,
        ];
    }
}
