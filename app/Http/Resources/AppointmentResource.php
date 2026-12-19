<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Appointment */
class AppointmentResource extends JsonResource
{
    /**
     * @return array{id: int, booking_reference: string, doctor_id: int, doctor_slot_id: int, starts_at: string,
     *     ends_at: string, status: string, cancelled_at?: string|null, cancellation_reason?: string|null}
     */
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'booking_reference' => $this->booking_reference,
            'doctor_id' => $this->slot->doctor_id,
            'doctor_slot_id' => $this->doctor_slot_id,
            'starts_at' => $this->slot->starts_at->toIso8601String(),
            'ends_at' => $this->slot->ends_at->toIso8601String(),
            'status' => $this->status->value,
        ];

        if ($this->status === AppointmentStatus::Cancelled) {
            $data['cancelled_at'] = $this->cancelled_at?->toIso8601String();
            $data['cancellation_reason'] = $this->cancellation_reason;
        }

        return $data;
    }
}
