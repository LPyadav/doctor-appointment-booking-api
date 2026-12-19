<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DoctorAvailability;
use App\Models\DoctorSlot;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DoctorSlot> */
class DoctorSlotFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['doctor_availability_id' => DoctorAvailability::factory()];
    }

    public function configure(): static
    {
        return $this->afterMaking(static function (DoctorSlot $slot): void {
            $availability = $slot->availability;
            $slot->doctor_id ??= $availability->doctor_id;
            $slot->starts_at ??= $availability->starts_at;
            $slot->ends_at ??= $slot->starts_at->addMinutes($availability->slot_duration_minutes);
        });
    }
}
