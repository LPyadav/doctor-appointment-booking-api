<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Weekday;
use App\Models\DoctorWeeklyAvailability;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DoctorWeeklyAvailability> */
class DoctorWeeklyAvailabilityFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'doctor_id' => User::factory()->doctor(),
            'timezone' => 'Asia/Kolkata',
            'slot_duration_minutes' => 60,
            'days' => array_replace(array_fill_keys(Weekday::values(), []), [
                Weekday::Sunday->value => [[
                    'start_time' => '10:00',
                    'end_time' => '17:00',
                    'breaks' => [
                        ['start_time' => '13:00', 'end_time' => '14:00', 'label' => 'Lunch'],
                        ['start_time' => '15:00', 'end_time' => '15:30', 'label' => 'Afternoon break'],
                    ],
                ]],
            ]),
        ];
    }
}
