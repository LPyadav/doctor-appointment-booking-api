<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Appointment;
use Illuminate\Foundation\Http\FormRequest;

class RecordAppointmentAttendanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $appointment = $this->route('appointment');

        return $appointment instanceof Appointment && ($this->user()?->can('recordAttendance', $appointment) ?? false);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['status' => ['required', 'in:scheduled,completed,no_show']];
    }
}
