<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Exceptions\DatedAvailabilityConflictException;
use App\Models\DoctorAvailability;
use App\Models\DoctorAvailabilityClosure;
use App\Models\DoctorSlot;
use App\Models\DoctorWeeklyAvailability;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DoctorAvailabilityService
{
    public function __construct(
        private readonly WeeklySlotProjector $weeklySlots,
        private readonly DoctorCalendar $calendar,
        private readonly SlotReconciler $reconciler,
    ) {
    }

    public function saveDatedWindow(
        User $doctor,
        string $date,
        string $startTime,
        string $endTime,
        int $durationMinutes,
    ): DoctorAvailability {
        return DB::transaction(function () use ($doctor, $date, $startTime, $endTime, $durationMinutes): DoctorAvailability {
            $lockedDoctor = $this->lockDoctor($doctor->getKey());
            $now = CarbonImmutable::now('UTC');
            $timezone = $this->calendar->timezone($lockedDoctor);
            [$dayStart, $dayEnd] = $this->calendar->dayBounds($date, $timezone);

            if ($date < $now->setTimezone($timezone)->toDateString()) {
                throw ValidationException::withMessages(['date' => "Choose today or a future date in the doctor's timezone."]);
            }

            $startsAt = $this->calendar->wallTime($date, $startTime, $timezone, 'start_time');
            $endsAt = $this->calendar->wallTime($date, $endTime, $timezone, 'end_time');

            if ($durationMinutes < 1 || $startsAt->addMinutes($durationMinutes)->gt($endsAt)) {
                throw ValidationException::withMessages([
                    'slot_duration_minutes' => 'At least one full slot must fit inside the availability window.',
                ]);
            }

            $availability = $this->findDatedWindow($lockedDoctor, $dayStart, $dayEnd) ?? $lockedDoctor->availabilities()->make();
            $availability->fill([
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'slot_duration_minutes' => $durationMinutes,
                'manual_day_starts_at' => $dayStart,
                'manual_day_ends_at' => $dayEnd,
            ])->save();

            $slots = $this->lockSlotsOverlapping($lockedDoctor, $dayStart, $dayEnd);
            $candidates = $this->withoutClosures($doctor->getKey(), iterator_to_array($this->datedCandidates($availability), false));
            $this->reconciler->replace($availability, $slots, $now, $candidates);

            return $availability;
        }, attempts: 3);
    }

    public function generateWeeklyDate(int $doctorId, string $localDate): int
    {
        return DB::transaction(function () use ($doctorId, $localDate): int {
            $doctor = $this->lockDoctor($doctorId);
            $schedule = $doctor->weeklyAvailability()->firstOrFail();

            return $this->publishWeeklyDate($doctor, $schedule, $localDate, CarbonImmutable::now('UTC'));
        }, attempts: 3);
    }

    public function generateWeeklyWindow(int $doctorId, int $windowDays): int
    {
        return DB::transaction(function () use ($doctorId, $windowDays): int {
            $doctor = $this->lockDoctor($doctorId);
            $schedule = $doctor->weeklyAvailability()->firstOrFail();
            $now = CarbonImmutable::now('UTC');
            $localDate = $now->setTimezone($schedule->timezone)->toDateString();
            $firstDate = CarbonImmutable::parse($localDate, 'UTC');
            $published = 0;

            for ($offset = 0; $offset < $windowDays; $offset++) {
                $date = $firstDate->addDays($offset)->toDateString();
                $published += $this->publishWeeklyDate($doctor, $schedule, $date, $now);
            }

            return $published;
        }, attempts: 3);
    }

    private function lockDoctor(int $doctorId): User
    {
        return User::query()->where('role', UserRole::Doctor)->lockForUpdate()->findOrFail($doctorId);
    }

    /** @param array{CarbonImmutable, CarbonImmutable}|null $range */
    private function publishWeeklyDate(
        User $doctor,
        DoctorWeeklyAvailability $schedule,
        string $localDate,
        CarbonImmutable $now,
        ?array $range = null,
    ): int {
        $future = $this->futureCandidates($this->weeklySlots->project($schedule, $localDate), $now, $range);
        $candidates = $this->withoutClosures($doctor->getKey(), $this->withoutDatedWindows($doctor, $future));
        $availability = $doctor->availabilities()->where('weekly_date', $localDate)->first();

        if ($candidates === []) {
            if ($range !== null || $availability === null) {
                return 0;
            }

            $slots = $this->lockSlotsOverlapping($doctor, $availability->starts_at, $availability->ends_at);

            return $this->reconciler->replace($availability, $slots, $now, $candidates);
        }

        $startsAt = min(array_column($candidates, 'starts_at'));
        $endsAt = max(array_column($candidates, 'ends_at'));
        $rangeStart = $availability?->starts_at->min($startsAt) ?? $startsAt;
        $rangeEnd = $availability?->ends_at->max($endsAt) ?? $endsAt;
        $availability ??= $doctor->availabilities()->make(['weekly_date' => $localDate]);
        $availability->slot_duration_minutes = $schedule->slot_duration_minutes;

        if ($range !== null) {
            $availability->fill(['starts_at' => $rangeStart, 'ends_at' => $rangeEnd])->save();
            $slots = $this->lockSlotsOverlapping($doctor, $startsAt, $endsAt);

            return $this->reconciler->publishMissing($availability, $slots, $now, $candidates);
        }

        $availability->fill(['starts_at' => $startsAt, 'ends_at' => $endsAt])->save();
        $slots = $this->lockSlotsOverlapping($doctor, $rangeStart, $rangeEnd);

        return $this->reconciler->replace($availability, $slots, $now, $candidates);
    }

    /**
     * @param iterable<array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}> $candidates
     * @param array{CarbonImmutable, CarbonImmutable}|null $range
     * @return list<array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}>
     */
    private function futureCandidates(iterable $candidates, CarbonImmutable $now, ?array $range): array
    {
        $future = [];

        foreach ($candidates as $candidate) {
            if ($candidate['starts_at']->gt($now) && ($range === null
                || ($candidate['starts_at']->lt($range[1]) && $candidate['ends_at']->gt($range[0])))) {
                $future[] = $candidate;
            }
        }

        return $future;
    }

    /**
     * @param list<array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}> $candidates
     * @return list<array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}>
     */
    private function withoutDatedWindows(User $doctor, array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }

        $first = min(array_column($candidates, 'starts_at'));
        $last = max(array_column($candidates, 'ends_at'));
        $overrides = $this->datedWindowsOverlapping($doctor, $first, $last);

        return array_values(array_filter($candidates, static fn (array $candidate): bool =>
            !$overrides->contains(static fn (DoctorAvailability $window): bool =>
                $candidate['starts_at']->lt($window->manual_day_ends_at)
                && $candidate['ends_at']->gt($window->manual_day_starts_at))));
    }

    /**
     * @param list<array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}> $candidates
     * @return list<array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}>
     */
    private function withoutClosures(int $doctorId, array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }

        $closures = DoctorAvailabilityClosure::query()->where('doctor_id', $doctorId)
            ->where('starts_at', '<', max(array_column($candidates, 'ends_at')))
            ->where('ends_at', '>', min(array_column($candidates, 'starts_at')))
            ->get(['starts_at', 'ends_at']);

        if ($closures->isEmpty()) {
            return $candidates;
        }

        return array_values(array_filter($candidates, static function (array $candidate) use ($closures): bool {
            return !$closures->contains(static fn (DoctorAvailabilityClosure $closure): bool =>
                $closure->starts_at->lt($candidate['ends_at']) && $closure->ends_at->gt($candidate['starts_at']));
        }));
    }

    /** @return LengthAwarePaginator<int, DoctorSlot> */
    public function listBookableSlots(User $doctor, ?string $date): LengthAwarePaginator
    {
        $slots = DoctorSlot::query()
            ->where('doctor_id', $doctor->getKey())
            ->where('published_starts_at', '>', CarbonImmutable::now('UTC'))
            ->whereNotExists(static fn (QueryBuilder $occupied): QueryBuilder =>
                $occupied->selectRaw('1')->from('doctor_slots as booked_slots')
                    ->join('slot_reservations', 'slot_reservations.doctor_slot_id', '=', 'booked_slots.id')
                    ->whereColumn('booked_slots.doctor_id', 'doctor_slots.doctor_id')
                    ->whereColumn('booked_slots.starts_at', '<', 'doctor_slots.ends_at')
                    ->whereColumn('booked_slots.ends_at', '>', 'doctor_slots.starts_at'))
            ->orderBy('published_starts_at');

        if ($date !== null) {
            [$start, $end] = $this->calendar->dayBounds($date, $this->calendar->timezone($doctor));
            $slots->where('published_starts_at', '>=', $start)->where('published_starts_at', '<', $end);
        }

        return $slots->paginate(50)->appends(['date' => $date]);
    }

    /** @return Collection<int, DoctorSlot> */
    public function lockSlotsForRelease(User $doctor, DoctorSlot $slot, int ...$additionalSlotIds): Collection
    {
        [$from, $to] = DoctorCalendar::utcWindowDays($slot->starts_at, $slot->ends_at);

        foreach ($this->datedWindowsOverlapping($doctor, $slot->starts_at, $slot->ends_at) as $availability) {
            $from = min($from, $availability->manual_day_starts_at);
            $to = max($to, $availability->manual_day_ends_at);
        }

        return $this->lockSlotsOverlapping($doctor, $from, $to, $slot->getKey(), ...$additionalSlotIds);
    }

    /**
     * Lock slots in ID order after locking the doctor's row.
     *
     * @return Collection<int, DoctorSlot>
     */
    private function lockSlotsOverlapping(
        User $doctor,
        CarbonImmutable $from,
        CarbonImmutable $to,
        int ...$additionalSlotIds,
    ): Collection {
        return DoctorSlot::query()
            ->where('doctor_id', $doctor->getKey())
            ->where(static function (Builder $query) use ($from, $to, $additionalSlotIds): void {
                $query->where(static function (Builder $daySlots) use ($from, $to): void {
                    $daySlots->where('starts_at', '<', $to)
                        ->where('ends_at', '>', $from)
                        ->where(static function (Builder $visibleSlots): void {
                            $visibleSlots->whereNull('withdrawn_at')->orWhereHas('reservation');
                        });
                });

                if ($additionalSlotIds !== []) {
                    $query->orWhereKey($additionalSlotIds);
                }
            })
            ->withExists('reservation')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    public function reconcileAfterRelease(
        User $doctor,
        DoctorSlot $released,
        CarbonImmutable $now,
    ): void {
        $availability = $released->availability()->firstOrFail();
        $wasWeekly = $availability->getRawOriginal('weekly_date') !== null;
        if ($released->withdrawn_at === null && $wasWeekly) {
            return;
        }

        $overrides = $this->datedWindowsOverlapping($doctor, $released->starts_at, $released->ends_at);

        if ($released->withdrawn_at === null) {
            if ($overrides->isEmpty()) {
                $released->withdrawn_at = $now;
                $released->save();
            }

            return;
        }

        $range = [$released->starts_at, $released->ends_at];
        $overrides = $overrides->filter(static fn (DoctorAvailability $window): bool =>
            $window->starts_at->lt($released->ends_at) && $window->ends_at->gt($released->starts_at));
        $this->publishDatedSlotsInRange($doctor, $overrides, $range, $now);

        if ($wasWeekly) {
            $this->publishWeeklySlotsInRange($doctor, $range, $now);
        }
    }

    /** @return Collection<int, DoctorAvailability> */
    private function datedWindowsOverlapping(User $doctor, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $doctor->availabilities()
            ->where('manual_day_starts_at', '<', $to)
            ->where('manual_day_ends_at', '>', $from)
            ->orderBy('id')
            ->get();
    }

    /** Reconcile against the current schedule while the caller holds the doctor's lock. */
    public function reconcileAfterClosureRemoval(
        User $doctor,
        DoctorAvailabilityClosure $closure,
        CarbonImmutable $now,
    ): void {
        if ($closure->ends_at->lte($now)) {
            return;
        }

        $range = [$closure->starts_at, $closure->ends_at];
        $datedWindows = $doctor->availabilities()
            ->whereNull('weekly_date')
            ->where('starts_at', '<', $closure->ends_at)
            ->where('ends_at', '>', $closure->starts_at)
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        $this->publishDatedSlotsInRange($doctor, $datedWindows, $range, $now);
        $this->publishWeeklySlotsInRange($doctor, $range, $now);
    }

    /**
     * @param iterable<DoctorAvailability> $windows
     * @param array{CarbonImmutable, CarbonImmutable} $range
     */
    private function publishDatedSlotsInRange(User $doctor, iterable $windows, array $range, CarbonImmutable $now): void
    {
        foreach ($windows as $availability) {
            $future = $this->futureCandidates($this->datedCandidates($availability), $now, $range);
            $candidates = $this->withoutClosures($doctor->getKey(), $future);

            if ($candidates !== []) {
                $slots = $this->lockSlotsOverlapping(
                    $doctor,
                    min(array_column($candidates, 'starts_at')),
                    max(array_column($candidates, 'ends_at')),
                );
                $this->reconciler->publishMissing($availability, $slots, $now, $candidates);
            }
        }

    }

    /** @param array{CarbonImmutable, CarbonImmutable} $range */
    private function publishWeeklySlotsInRange(User $doctor, array $range, CarbonImmutable $now): void
    {
        $schedule = $doctor->weeklyAvailability()->first();

        if ($schedule === null) {
            return;
        }

        [$startsAt, $endsAt] = $range;
        $localStart = $startsAt->setTimezone($schedule->timezone);
        $localEnd = $endsAt->subSecond()->setTimezone($schedule->timezone);
        $lastSupportedDay = CarbonImmutable::parse('9999-12-31', 'UTC');

        if ($localStart->year > $lastSupportedDay->year) {
            return;
        }

        $firstDay = CarbonImmutable::parse($localStart->toDateString(), 'UTC');
        $lastDay = $localEnd->year > $lastSupportedDay->year
            ? $lastSupportedDay
            : CarbonImmutable::parse($localEnd->toDateString(), 'UTC');

        for ($day = $firstDay; $day->lte($lastDay); $day = $day->addDay()) {
            $this->publishWeeklyDate($doctor, $schedule, $day->toDateString(), $now, $range);
        }
    }

    private function findDatedWindow(
        User $doctor,
        CarbonImmutable $dayStart,
        CarbonImmutable $dayEnd,
    ): ?DoctorAvailability {


        $windows = $doctor->availabilities()
            ->where('starts_at', '<', $dayEnd)
            ->where('ends_at', '>', $dayStart)
            ->orderBy('starts_at')
            ->get()
            ->filter(static fn (DoctorAvailability $window): bool => $window->getRawOriginal('weekly_date') === null);

        $availability = $windows->first();

        if ($windows->count() > 1 || ($availability !== null && (
            $availability->starts_at->lt($dayStart) || $availability->ends_at->gt($dayEnd)
        ))) {
            throw new DatedAvailabilityConflictException();
        }

        return $availability;
    }

    /** @return iterable<array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}> */
    private function datedCandidates(DoctorAvailability $availability): iterable
    {
        for ($start = $availability->starts_at; $start->lt($availability->ends_at); $start = $end) {
            $end = $start->addMinutes($availability->slot_duration_minutes);

            if ($end->gt($availability->ends_at)) {
                return;
            }

            yield ['starts_at' => $start, 'ends_at' => $end];
        }
    }
}
