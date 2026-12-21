<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class ListAppointmentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Appointment::class) ?? false;
    }

    /** @return array<string, list<string|Enum>> */
    public function rules(): array
    {
        return [
            'doctor_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'status' => ['sometimes', 'required', Rule::enum(AppointmentStatus::class)],
            'starts_from' => ['sometimes', 'required', 'date_format:Y-m-d,Y-m-d\TH:i:sP'],
            'starts_before' => ['sometimes', 'required', 'date_format:Y-m-d,Y-m-d\TH:i:sP', ...($this->has('starts_from') ? ['after:starts_from'] : [])],
            'sort' => ['sometimes', 'required', 'in:starts_at,-starts_at'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ];
    }
}
