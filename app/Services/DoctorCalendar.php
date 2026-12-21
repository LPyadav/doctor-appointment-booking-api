<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

final class DoctorCalendar
{
    /** @return array{CarbonImmutable, CarbonImmutable} */
    public static function utcWindowDays(CarbonImmutable $startsAt, CarbonImmutable $endsAt): array
    {
        $endOfWindow = $endsAt->utc()->subSecond()->startOfDay()->addDay();
        $lastRepresentableInstant = CarbonImmutable::parse('9999-12-31 23:59:59', 'UTC');

        return [$startsAt->utc()->startOfDay(), min($endOfWindow, $lastRepresentableInstant)];
    }

    public function timezone(User $doctor): string
    {
        return $doctor->weeklyAvailability()->value('timezone') ?? 'UTC';
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    public function dayBounds(string $date, string $timezone): array
    {
        $nextDate = CarbonImmutable::parse($date, 'UTC')->addDay();
        if ($nextDate->year > 9999) {
            throw ValidationException::withMessages(['date' => 'Choose a date before 9999-12-31.']);
        }

        $start = CarbonImmutable::parse($date, $timezone)->startOfDay();
        if ($start->toDateString() !== $date) {
            throw ValidationException::withMessages(['date' => "The date does not exist in the doctor's timezone."]);
        }

        $end = CarbonImmutable::parse($nextDate->toDateString(), $timezone)->startOfDay();

        return [$start->utc(), $end->utc()];
    }

    public function wallTime(string $date, string $time, string $timezone, string $field): CarbonImmutable
    {
        $wall = CarbonImmutable::parse($date.' '.$time, 'UTC')->getTimestamp();
        $zone = new DateTimeZone($timezone);
        $transitions = $zone->getTransitions($wall - 86400, $wall + 86400);
        $offsets = array_unique(array_column($transitions ?: [['offset' => $zone->getOffset(CarbonImmutable::parse($date, 'UTC'))]], 'offset'));
        $resolved = $this->resolveInstant($wall, $zone, $offsets);

        if ($resolved === null) {
            throw ValidationException::withMessages([$field => "Choose an unambiguous local time in the doctor's timezone."]);
        }

        return $resolved;
    }

    /** @param array<int, int> $offsets */
    public function resolveInstant(int $wallTime, DateTimeZone $timezone, array $offsets): ?CarbonImmutable
    {
        $resolved = null;
        foreach ($offsets as $offset) {
            $instant = CarbonImmutable::createFromTimestampUTC($wallTime - $offset);
            if ($timezone->getOffset($instant) === $offset) {
                if ($resolved !== null) {
                    return null;
                }

                $resolved = $instant;
            }
        }

        return $resolved;
    }
}
