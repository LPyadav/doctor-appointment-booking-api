<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DoctorAvailability;
use App\Models\DoctorSlot;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as Slots;

final class SlotReconciler
{
    public function __construct(private readonly AppointmentNotifications $notifications)
    {
    }

    /** @param list<int> $slotIds IDs of published slots locked by the caller. */
    public function withdraw(array $slotIds, CarbonImmutable $now): void
    {
        if ($slotIds === []) {
            return;
        }

        DoctorSlot::query()->whereKey($slotIds)->update(['withdrawn_at' => $now]);
        $this->notifications->recordWithdrawals($slotIds);
    }

    /**
     * @param Collection<int, DoctorSlot> $slots
     * @param list<array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}> $candidates
     */
    public function replace(
        DoctorAvailability $availability,
        Collection $slots,
        CarbonImmutable $now,
        array $candidates,
    ): int {
        $published = $this->published($slots, $now);
        $weekly = $availability->getRawOriginal('weekly_date') !== null;
        $occupied = $slots->filter(static fn (DoctorSlot $slot): bool =>
            $slot->ends_at->gt($now) && ($slot->reservation_exists
                || ($weekly && $slot->withdrawn_at === null && $slot->doctor_availability_id !== $availability->id)));
        $withdraw = $weekly ? $published->where('doctor_availability_id', $availability->id) : $published;

        return $this->apply($availability, $now, $candidates, $published, $occupied, $withdraw->pluck('id')->keyBy(static fn (int $id): int => $id));
    }

    /**
     * @param Collection<int, DoctorSlot> $slots
     * @param list<array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}> $candidates
     */
    public function publishMissing(DoctorAvailability $availability, Collection $slots, CarbonImmutable $now, array $candidates): int
    {
        $occupied = $slots->filter(static fn (DoctorSlot $slot): bool =>
            $slot->ends_at->gt($now) && ($slot->reservation_exists || $slot->withdrawn_at === null));

        return $this->apply($availability, $now, $candidates, $this->published($slots, $now), $occupied, collect());
    }

    /** @param Collection<int, DoctorSlot> $slots @return Collection<int, DoctorSlot> */
    private function published(Collection $slots, CarbonImmutable $now): Collection
    {
        return $slots->filter(static fn (DoctorSlot $slot): bool => $slot->withdrawn_at === null && $slot->starts_at->gt($now));
    }

    /**
     * @param list<array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}> $candidates
     * @param Collection<int, DoctorSlot> $published
     * @param Collection<int, DoctorSlot> $occupied
     * @param Slots<int, int> $withdrawnIds
     */
    private function apply(
        DoctorAvailability $availability,
        CarbonImmutable $now,
        array $candidates,
        Collection $published,
        Collection $occupied,
        Slots $withdrawnIds,
    ): int {
        $matchingSlots = $published->where('doctor_availability_id', $availability->id)
            ->keyBy(static fn (DoctorSlot $slot): int => $slot->starts_at->getTimestamp());
        $newSlots = [];

        foreach ($candidates as ['starts_at' => $start, 'ends_at' => $end]) {
            if ($start->lte($now)) {
                continue;
            }

            $existing = $matchingSlots->get($start->getTimestamp());
            $matching = $existing?->ends_at->eq($end) ? $existing : null;
            if ($occupied->contains(static fn (DoctorSlot $slot): bool =>
                $slot->id !== $matching?->id && $slot->starts_at->lt($end) && $slot->ends_at->gt($start))) {
                continue;
            }

            if ($matching !== null) {
                $withdrawnIds->forget($matching->id);
                continue;
            }

            $newSlots[] = [
                'doctor_id' => $availability->doctor_id,
                'doctor_availability_id' => $availability->id,
                'starts_at' => $start,
                'ends_at' => $end,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $this->withdraw($withdrawnIds->values()->all(), $now);

        foreach (array_chunk($newSlots, 100) as $batch) {
            DoctorSlot::query()->insert($batch);
        }

        return count($newSlots);
    }
}
