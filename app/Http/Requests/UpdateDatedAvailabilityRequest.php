<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\DoctorWeeklyAvailability;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDatedAvailabilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', DoctorWeeklyAvailability::class) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'date' => ['bail', 'required', 'date_format:Y-m-d'],
            'start_time' => ['bail', 'required', 'date_format:H:i'],
            'end_time' => ['bail', 'required', 'date_format:H:i', 'after:start_time'],
            'slot_duration_minutes' => ['required', 'integer', 'between:1,1439'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['date' => $this->route('date')]);
    }

}
