<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Exceptions\DatedAvailabilityConflictException;
use App\Models\DoctorAvailability;
use App\Models\DoctorSlot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DoctorAvailabilityService
{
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
            $lockedDoctor = User::query()
                ->where('role', UserRole::Doctor)
                ->lockForUpdate()
                ->findOrFail($doctor->getKey());

            $dayStart = $startsAt->startOfDay();
            $availability = $this->findDatedWindow($lockedDoctor, $dayStart) ?? $lockedDoctor->availabilities()->make();

            $availability->fill([
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'slot_duration_minutes' => $durationMinutes,
            ])->save();

            $slots = $this->lockSlotsForDay($lockedDoctor, $dayStart);
            $this->reconcileSlots($availability, $slots, CarbonImmutable::now('UTC'));

            return $availability;
        }, attempts: 3);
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

    /**
     * Lock this day's slots after the transaction has locked the doctor.
     *
     * @return Collection<int, DoctorSlot>
     */
    public function lockSlotsForDay(User $doctor, CarbonImmutable $dayStart, int ...$additionalSlotIds): Collection
    {
        return DoctorSlot::query()
            ->where('doctor_id', $doctor->getKey())
            ->where(static function (Builder $query) use ($dayStart, $additionalSlotIds): void {
                $query->where(static function (Builder $daySlots) use ($dayStart): void {
                    $daySlots->where('starts_at', '>=', $dayStart)
                        ->where('starts_at', '<', $dayStart->addDay())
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

    /** @param Collection<int, DoctorSlot> $slots Slots locked before the reservation was released. */
    public function reconcileAfterRelease(
        User $doctor,
        DoctorSlot $released,
        Collection $slots,
        CarbonImmutable $now,
        ?int $reservedSlotId = null,
    ): void {
        $dayStart = $released->starts_at->startOfDay();

        try {
            $availability = $this->findDatedWindow($doctor, $dayStart);
        } catch (DatedAvailabilityConflictException) {
            $availability = null;
        }

        if ($availability === null) {
            if ($released->withdrawn_at === null) {
                $released->withdrawn_at = $now;
                $released->save();
            }

            return;
        }

        $daySlots = $slots->filter(static fn (DoctorSlot $slot): bool => $slot->starts_at->isSameDay($dayStart));

        $this->reconcileSlots($availability, $daySlots, $now, $released->getKey(), $reservedSlotId);
    }

    private function findDatedWindow(User $doctor, CarbonImmutable $dayStart): ?DoctorAvailability
    {
        $dayEnd = $dayStart->addDay();
        $windows = $doctor->availabilities()
            ->where('starts_at', '<', $dayEnd)
            ->where('ends_at', '>', $dayStart)
            ->orderBy('starts_at')
            ->limit(2)
            ->get();

        $availability = $windows->first();

        if ($windows->count() > 1 || ($availability !== null && (
            $availability->starts_at->lt($dayStart) || $availability->ends_at->gt($dayEnd)
        ))) {
            throw new DatedAvailabilityConflictException();
        }

        return $availability;
    }

    /** @param Collection<int, DoctorSlot> $slots */
    private function reconcileSlots(
        DoctorAvailability $availability,
        Collection $slots,
        CarbonImmutable $now,
        ?int $releasedSlotId = null,
        ?int $reservedSlotId = null,
    ): void {
        $published = $slots
            ->filter(static fn (DoctorSlot $slot): bool => $slot->withdrawn_at === null && $slot->starts_at->gt($now))
            ->keyBy(static fn (DoctorSlot $slot): int => $slot->starts_at->getTimestamp());
        $reserved = $slots
            ->filter(static fn (DoctorSlot $slot): bool =>
                $slot->getKey() !== $releasedSlotId && $slot->ends_at->gt($now)
                && ($slot->reservation_exists || $slot->getKey() === $reservedSlotId))
            ->map(static fn (DoctorSlot $slot): array => [
                'id' => $slot->getKey(),
                'start' => $slot->starts_at->getTimestamp(),
                'end' => $slot->ends_at->getTimestamp(),
            ]);

        $withdrawnIds = $published->pluck('id')->keyBy(static fn (int $id): int => $id);
        $newSlots = [];
        for ($slotStart = $availability->starts_at; $slotStart->lt($availability->ends_at); $slotStart = $slotEnd) {
            $slotEnd = $slotStart->addMinutes($availability->slot_duration_minutes);

            if ($slotEnd->gt($availability->ends_at)) {
                break;
            }

            if ($slotStart->lte($now)) {
                continue;
            }

            $startsAt = $slotStart->getTimestamp();
            $endsAt = $slotEnd->getTimestamp();
            $existing = $published->get($startsAt);
            $matching = $existing?->ends_at->eq($slotEnd) ? $existing : null;

            $overlapsReservation = $reserved->contains(static fn (array $slot): bool =>
                $slot['id'] !== $matching?->getKey() && $slot['start'] < $endsAt && $slot['end'] > $startsAt);

            if ($overlapsReservation) {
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
    }
}
