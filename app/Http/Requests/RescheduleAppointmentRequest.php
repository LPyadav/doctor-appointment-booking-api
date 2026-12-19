<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Appointment;
use Illuminate\Foundation\Http\FormRequest;

class RescheduleAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $appointment = $this->route('appointment');

        return $appointment instanceof Appointment && ($this->user()?->can('reschedule', $appointment) ?? false);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'target_slot_id' => ['bail', 'required', 'integer', 'min:1', 'exists:doctor_slots,id'],
        ];
    }
}
