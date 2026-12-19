<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Appointment;
use App\Models\SlotReservation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SlotReservation> */
class SlotReservationFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['appointment_id' => Appointment::factory()];
    }

    public function configure(): static
    {
        return $this->afterMaking(static function (SlotReservation $reservation): void {
            $reservation->doctor_slot_id ??= $reservation->appointment->doctor_slot_id;
        });
    }
}
