<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\DoctorAvailability;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DoctorAvailability */
class DoctorAvailabilityResource extends JsonResource
{
    public function __construct(DoctorAvailability $availability, private readonly string $date)
    {
        parent::__construct($availability);
    }

    /** @return array{id: int, doctor_id: int, date: string, starts_at: string, ends_at: string, slot_duration_minutes: int} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'doctor_id' => $this->doctor_id,
            'date' => $this->date,
            'starts_at' => $this->starts_at->toIso8601String(),
            'ends_at' => $this->ends_at->toIso8601String(),
            'slot_duration_minutes' => $this->slot_duration_minutes,
        ];
    }
}
