<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\DoctorAvailabilityClosure;
use Illuminate\Foundation\Http\FormRequest;

class DoctorAvailabilityClosureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', DoctorAvailabilityClosure::class) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['date' => ['required', 'date_format:Y-m-d']];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['date' => $this->route('date')]);
    }
}
