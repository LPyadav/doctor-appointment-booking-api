<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\DoctorAvailabilityClosure;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DoctorAvailabilityClosure */
class DoctorAvailabilityClosureResource extends JsonResource
{
    /** @return array{id: int, doctor_id: int, date: string, timezone: string, starts_at: string, ends_at: string} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'doctor_id' => $this->doctor_id,
            'date' => $this->closed_on,
            'timezone' => $this->timezone,
            'starts_at' => $this->starts_at->toIso8601String(),
            'ends_at' => $this->ends_at->toIso8601String(),
        ];
    }
}
