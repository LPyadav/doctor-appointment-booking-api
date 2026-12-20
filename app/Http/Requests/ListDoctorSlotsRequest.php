<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class ListDoctorSlotsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $doctor = $this->route('doctor');

        return $doctor instanceof User && ($this->user()?->can('viewBookableSlots', $doctor) ?? false);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'date' => ['sometimes', 'required', 'date_format:Y-m-d'],
        ];
    }

    public function requestedDate(): ?CarbonImmutable
    {
        $date = $this->validated('date');

        return $date === null ? null : CarbonImmutable::parse($date, 'UTC');
    }
}
