<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DoctorAvailabilityClosure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DoctorAvailabilityClosure> */
class DoctorAvailabilityClosureFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        $startsAt = CarbonImmutable::tomorrow('UTC');

        return [
            'doctor_id' => User::factory()->doctor(),
            'closed_on' => $startsAt->toDateString(),
            'timezone' => 'UTC',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addDay(),
        ];
    }
}
