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
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DoctorAvailabilityService
{
    public function __construct(private readonly WeeklySlotProjector $weeklySlots)
    {
    }

    public function saveDatedWindow(
        User $doctor,
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
        int $durationMinutes,
    ): DoctorAvailability {
        if ($durationMinutes < 1 || $startsAt->addMinutes($durationMinutes)->gt($endsAt)) {
            throw ValidationException::withMessages([
                'slot_duration_minutes' => 'At least one full slot must fit inside the availability window.',
            ]);
        }

        return DB::transaction(function () use ($doctor, $startsAt, $endsAt, $durationMinutes): DoctorAvailability {
            $lockedDoctor = $this->lockDoctor($doctor->getKey());

            $dayStart = $startsAt->startOfDay();
            $availability = $this->findDatedWindow($lockedDoctor, $dayStart) ?? $lockedDoctor->availabilities()->make();

            $availability->fill([
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'slot_duration_minutes' => $durationMinutes,
            ])->save();

            $slots = $this->lockSlotsOverlapping($lockedDoctor, $dayStart, $dayStart->addDay());
            $this->reconcileSlots($availability, $slots, CarbonImmutable::now('UTC'));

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

            return $this->reconcileSlots($availability, $slots, $now, candidates: $candidates);
        }

        $startsAt = min(array_column($candidates, 'starts_at'));
        $endsAt = max(array_column($candidates, 'ends_at'));
        $rangeStart = $availability?->starts_at->min($startsAt) ?? $startsAt;
        $rangeEnd = $availability?->ends_at->max($endsAt) ?? $endsAt;
        $availability ??= $doctor->availabilities()->make(['weekly_date' => $localDate]);
        $availability->fill([
            'starts_at' => $range === null ? $startsAt : $rangeStart,
            'ends_at' => $range === null ? $endsAt : $rangeEnd,
            'slot_duration_minutes' => $schedule->slot_duration_minutes,
        ])->save();

        $slots = $this->lockSlotsOverlapping(
            $doctor,
            $range === null ? $rangeStart : $startsAt,
            $range === null ? $rangeEnd : $endsAt,
        );

        return $this->reconcileSlots($availability, $slots, $now, candidates: $candidates, publishMissingOnly: $range !== null);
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

        [$start, $end] = $this->utcDaysFor(
            min(array_column($candidates, 'starts_at')),
            max(array_column($candidates, 'ends_at')),
        );
        $manualWindows = $doctor->availabilities()
            ->whereNull('weekly_date')
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->get(['starts_at', 'ends_at']);

        return array_values(array_filter($candidates, function (array $candidate) use ($manualWindows): bool {
            [$from, $to] = $this->utcDaysFor($candidate['starts_at'], $candidate['ends_at']);

            return !$manualWindows->contains(static fn (DoctorAvailability $window): bool =>
                $window->starts_at->lt($to) && $window->ends_at->gt($from));
        }));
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
    public function listBookableSlots(User $doctor, ?CarbonImmutable $date): LengthAwarePaginator
    {
        $slots = DoctorSlot::query()
            ->where('doctor_id', $doctor->getKey())
            ->where('published_starts_at', '>', CarbonImmutable::now('UTC'))
            ->doesntHave('reservation')
            ->orderBy('published_starts_at');

        if ($date !== null) {
            $slots->where('published_starts_at', '>=', $date)
                ->where('published_starts_at', '<', $date->addDay());
        }

        return $slots->paginate(50)->appends(['date' => $date?->toDateString()]);
    }

    /** @return Collection<int, DoctorSlot> */
    public function lockSlotsForRelease(User $doctor, DoctorSlot $slot, int ...$additionalSlotIds): Collection
    {
        [$from, $to] = $this->utcDaysFor($slot->starts_at, $slot->ends_at);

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

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function utcDaysFor(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return [$start->startOfDay(), $end->subSecond()->startOfDay()->addDay()];
    }

    /** @param Collection<int, DoctorSlot> $slots Slots locked before the reservation was released. */
    public function reconcileAfterRelease(
        User $doctor,
        DoctorSlot $released,
        Collection $slots,
        CarbonImmutable $now,
        ?int $reservedSlotId = null,
    ): void {
        [$firstDay, $afterLastDay] = $this->utcDaysFor($released->starts_at, $released->ends_at);
        $reconciled = false;

        for ($day = $firstDay; $day->lt($afterLastDay); $day = $day->addDay()) {
            try {
                $availability = $this->findDatedWindow($doctor, $day);
            } catch (DatedAvailabilityConflictException) {
                continue;
            }

            if ($availability === null) {
                continue;
            }

            $end = $day->addDay();
            $daySlots = $slots->filter(static fn (DoctorSlot $slot): bool =>
                $slot->starts_at->lt($end) && $slot->ends_at->gt($day));
            $this->reconcileSlots($availability, $daySlots, $now, $released->getKey(), $reservedSlotId);
            $reconciled = true;
        }

        if (!$reconciled && $released->withdrawn_at === null && $released->availability->weekly_date === null) {
            $released->withdrawn_at = $now;
            $released->save();
        }

        if ($released->withdrawn_at !== null && $released->availability->weekly_date !== null) {
            $this->publishWeeklySlotsInRange($doctor, [$released->starts_at, $released->ends_at], $now);
        }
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

        foreach ($datedWindows as $availability) {
            $future = $this->futureCandidates($this->datedCandidates($availability), $now, $range);
            $candidates = $this->withoutClosures($doctor->getKey(), $future);

            if ($candidates !== []) {
                $slots = $this->lockSlotsOverlapping(
                    $doctor,
                    min(array_column($candidates, 'starts_at')),
                    max(array_column($candidates, 'ends_at')),
                );
                $this->reconcileSlots($availability, $slots, $now, candidates: $candidates, publishMissingOnly: true);
            }
        }

        $this->publishWeeklySlotsInRange($doctor, $range, $now);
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

    private function findDatedWindow(User $doctor, CarbonImmutable $dayStart): ?DoctorAvailability
    {
        $dayEnd = $dayStart->addDay();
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

    /**
     * @param Collection<int, DoctorSlot> $slots
     * @param list<array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}>|null $candidates
     */
    private function reconcileSlots(
        DoctorAvailability $availability,
        Collection $slots,
        CarbonImmutable $now,
        ?int $releasedSlotId = null,
        ?int $reservedSlotId = null,
        ?array $candidates = null,
        bool $publishMissingOnly = false,
    ): int {
        $weekly = $availability->getRawOriginal('weekly_date') !== null;
        $published = $slots
            ->filter(static fn (DoctorSlot $slot): bool => $slot->withdrawn_at === null && $slot->starts_at->gt($now));
        $matchingSlots = $published
            ->where('doctor_availability_id', $availability->getKey())
            ->keyBy(static fn (DoctorSlot $slot): int => $slot->starts_at->getTimestamp());
        $occupied = $slots
            ->filter(static fn (DoctorSlot $slot): bool =>
                $slot->getKey() !== $releasedSlotId && $slot->ends_at->gt($now)
                && ($slot->reservation_exists || $slot->getKey() === $reservedSlotId
                    || ($slot->withdrawn_at === null && ($publishMissingOnly
                        || ($weekly && $slot->doctor_availability_id !== $availability->getKey())))))
            ->map(static fn (DoctorSlot $slot): array => [
                'id' => $slot->getKey(),
                'start' => $slot->starts_at->getTimestamp(),
                'end' => $slot->ends_at->getTimestamp(),
            ]);

        $withdrawnIds = $publishMissingOnly
            ? collect()
            : ($weekly ? $matchingSlots : $published)->pluck('id')->keyBy(static fn (int $id): int => $id);
        $newSlots = [];
        $candidates ??= $this->withoutClosures(
            $availability->doctor_id,
            iterator_to_array($this->datedCandidates($availability), false),
        );

        foreach ($candidates as ['starts_at' => $slotStart, 'ends_at' => $slotEnd]) {
            if ($slotStart->lte($now)) {
                continue;
            }

            $startsAt = $slotStart->getTimestamp();
            $endsAt = $slotEnd->getTimestamp();
            $existing = $matchingSlots->get($startsAt);
            $matching = $existing?->ends_at->eq($slotEnd) ? $existing : null;

            $overlaps = $occupied->contains(static fn (array $slot): bool =>
                $slot['id'] !== $matching?->getKey() && $slot['start'] < $endsAt && $slot['end'] > $startsAt);

            if ($overlaps) {
                continue;
            }

            if ($matching !== null) {
                $withdrawnIds->forget($matching->getKey());
                continue;
            }

            $newSlots[] = [
                'doctor_id' => $availability->doctor_id,
                'doctor_availability_id' => $availability->getKey(),
                'starts_at' => $slotStart,
                'ends_at' => $slotEnd,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($withdrawnIds->isNotEmpty()) {
            DoctorSlot::query()->whereKey($withdrawnIds->values()->all())->update(['withdrawn_at' => $now]);
        }

        foreach (array_chunk($newSlots, 100) as $batch) {
            DoctorSlot::query()->insert($batch);
        }

        return count($newSlots);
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
