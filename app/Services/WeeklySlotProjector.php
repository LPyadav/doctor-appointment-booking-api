<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DoctorWeeklyAvailability;
use Carbon\CarbonImmutable;
use DateTimeZone;
use LogicException;

final class WeeklySlotProjector
{
    /** @return list<array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}> */
    public function project(DoctorWeeklyAvailability $schedule, string $localDate): array
    {
        $day = CarbonImmutable::parse($localDate, 'UTC')->startOfDay();
        $windows = $schedule->days[strtolower($day->format('l'))] ?? [];

        if ($windows === []) {
            return [];
        }

        $duration = $schedule->slot_duration_minutes;

        if ($duration < 1) {
            throw new LogicException('Weekly slot duration must be positive.');
        }

        $timezone = new DateTimeZone($schedule->timezone);
        $transitions = $timezone->getTransitions($day->subDay()->getTimestamp(), $day->addDays(2)->getTimestamp());
        $offsets = array_unique(array_column($transitions ?: [['offset' => $timezone->getOffset($day)]], 'offset'));
        $midnight = $day->getTimestamp();
        $slots = [];

        foreach ($windows as $window) {
            $breaks = array_map(fn (array $break): array => [
                $this->minutesSinceMidnight($break['start_time']),
                $this->minutesSinceMidnight($break['end_time']),
            ], $window['breaks'] ?? []);
            $start = $this->minutesSinceMidnight($window['start_time']);
            $windowEnd = $this->minutesSinceMidnight($window['end_time']);

            for ($end = $start + $duration; $end <= $windowEnd; $start = $end, $end += $duration) {
                if ($this->overlapsBreak($start, $end, $breaks)) {
                    continue;
                }

                $startsAt = $this->resolveInstant($midnight + $start * 60, $timezone, $offsets);
                $endsAt = $this->resolveInstant($midnight + $end * 60, $timezone, $offsets);

                if ($startsAt !== null && $endsAt !== null
                    && $endsAt->getTimestamp() - $startsAt->getTimestamp() === $duration * 60) {
                    $slots[] = ['starts_at' => $startsAt, 'ends_at' => $endsAt];
                }
            }
        }

        return $slots;
    }

    private function minutesSinceMidnight(string $time): int
    {
        [$hours, $minutes] = explode(':', $time);

        return (int) $hours * 60 + (int) $minutes;
    }

    /** @param list<array{int, int}> $breaks */
    private function overlapsBreak(int $start, int $end, array $breaks): bool
    {
        foreach ($breaks as [$breakStart, $breakEnd]) {
            if ($start < $breakEnd && $end > $breakStart) {
                return true;
            }
        }

        return false;
    }

    /**
     * Skip wall-clock times that are missing or repeated at a timezone transition.
     *
     * @param array<int, int> $offsets
     */
    private function resolveInstant(int $wallTime, DateTimeZone $timezone, array $offsets): ?CarbonImmutable
    {
        $resolved = null;

        foreach ($offsets as $offset) {
            $candidate = CarbonImmutable::createFromTimestampUTC($wallTime - $offset);

            if ($timezone->getOffset($candidate) !== $offset) {
                continue;
            }

            if ($resolved !== null) {
                return null;
            }

            $resolved = $candidate;
        }

        return $resolved;
    }
}
