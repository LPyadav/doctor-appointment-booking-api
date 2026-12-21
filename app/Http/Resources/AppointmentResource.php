<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\AppointmentStatus;
use App\Enums\BookingFor;
use App\Models\Appointment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Appointment */
class AppointmentResource extends JsonResource
{
    /**
     * @return array{id: int, booking_reference: string, booked_by_user_id: int|null, doctor_id: int, doctor_slot_id: int,
     *     slot_withdrawn_at: string|null, starts_at: string,
     *     ends_at: string, status: string, booked_for: string, attendee: array{name: string|null, relationship: string|null}|null,
     *     patient?: array{id: int, name: string}, cancelled_at?: string|null, cancellation_reason?: string|null}
     */
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'booking_reference' => $this->booking_reference,
            'booked_by_user_id' => $this->booked_by_user_id,
            'doctor_id' => $this->slot->doctor_id,
            'doctor_slot_id' => $this->doctor_slot_id,
            'slot_withdrawn_at' => $this->slot->withdrawn_at?->toIso8601String(),
            'starts_at' => $this->slot->starts_at->toIso8601String(),
            'ends_at' => $this->slot->ends_at->toIso8601String(),
            'status' => $this->status->value,
            'booked_for' => $this->booked_for->value,
            'attendee' => $this->booked_for === BookingFor::Other ? [
                'name' => $this->attendee_name,
                'relationship' => $this->attendee_relationship?->value,
            ] : null,
        ];

        if ($this->status === AppointmentStatus::Cancelled) {
            $data['cancelled_at'] = $this->cancelled_at?->toIso8601String();
            $data['cancellation_reason'] = $this->cancellation_reason;
        }

        if ($this->resource->relationLoaded('patient')) {
            $data['patient'] = ['id' => $this->patient->id, 'name' => $this->patient->name];
        }

        return $data;
    }
}
