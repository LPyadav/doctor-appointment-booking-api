<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\DoctorSlot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DoctorSlot */
class DoctorSlotResource extends JsonResource
{
    /** @return array{id: int, doctor_id: int, starts_at: string, ends_at: string} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'doctor_id' => $this->doctor_id,
            'starts_at' => $this->starts_at->toIso8601String(),
            'ends_at' => $this->ends_at->toIso8601String(),
        ];
    }
}
