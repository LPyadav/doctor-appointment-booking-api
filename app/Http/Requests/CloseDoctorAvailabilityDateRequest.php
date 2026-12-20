<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;

class CloseDoctorAvailabilityDateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === UserRole::Doctor;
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
