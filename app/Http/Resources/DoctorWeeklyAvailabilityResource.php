<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\DoctorWeeklyAvailability;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DoctorWeeklyAvailability */
class DoctorWeeklyAvailabilityResource extends JsonResource
{
    /** @return array{id: int, doctor_id: int, timezone: string, slot_duration_minutes: int, days: array<string, mixed>} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'doctor_id' => $this->doctor_id,
            'timezone' => $this->timezone,
            'slot_duration_minutes' => $this->slot_duration_minutes,
            'days' => $this->days,
        ];
    }
}
