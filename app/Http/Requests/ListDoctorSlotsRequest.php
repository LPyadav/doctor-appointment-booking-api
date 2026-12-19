<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class ListDoctorSlotsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === UserRole::Patient;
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
