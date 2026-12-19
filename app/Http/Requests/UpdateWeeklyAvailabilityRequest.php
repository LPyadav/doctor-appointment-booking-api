<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\Weekday;
use App\Models\DoctorWeeklyAvailability;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateWeeklyAvailabilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', DoctorWeeklyAvailability::class) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'timezone' => ['bail', 'required', 'string', 'timezone'],
            'slot_duration_minutes' => ['sometimes', 'bail', 'required', 'integer', 'between:1,1439'],
            'days' => ['present', 'array:'.implode(',', Weekday::values())],
            'days.*' => ['bail', 'array', 'list'],
            'days.*.*' => ['bail', 'required', 'array:start_time,end_time,breaks'],
            'days.*.*.start_time' => ['bail', 'required', 'date_format:H:i'],
            'days.*.*.end_time' => ['bail', 'required', 'date_format:H:i', 'after:days.*.*.start_time'],
            'days.*.*.breaks' => ['sometimes', 'bail', 'array', 'list'],
            'days.*.*.breaks.*' => ['bail', 'required', 'array:start_time,end_time,label'],
            'days.*.*.breaks.*.start_time' => ['bail', 'required', 'date_format:H:i'],
            'days.*.*.breaks.*.end_time' => ['bail', 'required', 'date_format:H:i', 'after:days.*.*.breaks.*.start_time'],
            'days.*.*.breaks.*.label' => ['sometimes', 'bail', 'required', 'string', 'max:80'],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [$this->validateSchedule(...)];
    }

    private function validateSchedule(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        foreach ($validator->validated()['days'] as $weekday => $windows) {
            $windowsPath = "days.{$weekday}";
            $this->rejectOverlaps($validator, $windows, $windowsPath);

            foreach ($windows as $windowIndex => $window) {
                $breaks = $window['breaks'] ?? [];
                $breaksPath = "{$windowsPath}.{$windowIndex}.breaks";
                $this->rejectOverlaps($validator, $breaks, $breaksPath);

                foreach ($breaks as $breakIndex => $break) {
                    if ($break['start_time'] < $window['start_time'] || $break['end_time'] > $window['end_time']) {
                        $validator->errors()->add("{$breaksPath}.{$breakIndex}", 'The break must fit within its working window.');
                    }
                }
            }
        }
    }

    /** @param list<array{start_time: string, end_time: string}> $periods */
    private function rejectOverlaps(Validator $validator, array $periods, string $path): void
    {
        uasort($periods, static fn (array $first, array $second): int => $first['start_time'] <=> $second['start_time']);

        $latestEnd = '';

        foreach ($periods as $index => $period) {
            if ($period['start_time'] < $latestEnd) {
                $validator->errors()->add("{$path}.{$index}.start_time", 'Time periods in this list must not overlap.');
            }

            $latestEnd = max($latestEnd, $period['end_time']);
        }
    }
}
