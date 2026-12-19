<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDatedAvailabilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === UserRole::Doctor;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'date' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'start_time' => ['bail', 'required', 'date_format:H:i'],
            'end_time' => ['bail', 'required', 'date_format:H:i', 'after:start_time'],
            'slot_duration_minutes' => ['required', 'integer', 'between:1,1439'],
        ];
    }

    public function startsAt(): CarbonImmutable
    {
        return $this->dateTimeFor('start_time');
    }

    public function endsAt(): CarbonImmutable
    {
        return $this->dateTimeFor('end_time');
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['date' => $this->route('date')]);
    }

    private function dateTimeFor(string $field): CarbonImmutable
    {
        return CarbonImmutable::parse($this->validated('date').' '.$this->validated($field), 'UTC');
    }
}
