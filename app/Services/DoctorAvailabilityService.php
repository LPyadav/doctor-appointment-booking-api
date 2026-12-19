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
            $dayEnd = $dayStart->addDay();
            $windows = $lockedDoctor->availabilities()
                ->where('starts_at', '<', $dayEnd)
                ->where('ends_at', '>', $dayStart)
                ->orderBy('starts_at')
                ->limit(2)
                ->get();

            $availability = $windows->first() ?? $lockedDoctor->availabilities()->make();

            if ($windows->count() > 1 || ($availability->exists && (
                $availability->starts_at->lt($dayStart) || $availability->ends_at->gt($dayEnd)
            ))) {
                throw new DatedAvailabilityConflictException();
            }

            $availability->fill([
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'slot_duration_minutes' => $durationMinutes,
            ])->save();

            $this->reconcileSlots($availability, $dayStart, $dayEnd);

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

    private function reconcileSlots(
        DoctorAvailability $availability,
        CarbonImmutable $dayStart,
        CarbonImmutable $dayEnd,
    ): void {
        $now = CarbonImmutable::now('UTC');
        $slots = DoctorSlot::query()
            ->where('doctor_id', $availability->doctor_id)
            ->where('starts_at', '>=', $dayStart)
            ->where('starts_at', '<', $dayEnd)
            ->where('ends_at', '>', $now)
            ->where(static function (Builder $query): void {
                $query->whereNull('withdrawn_at')->orWhereHas('reservation');
            })
            ->withExists('reservation')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $published = $slots
            ->filter(static fn (DoctorSlot $slot): bool => $slot->withdrawn_at === null && $slot->starts_at->gt($now))
            ->keyBy(static fn (DoctorSlot $slot): int => $slot->starts_at->getTimestamp());
        $reserved = $slots
            ->filter(static fn (DoctorSlot $slot): bool => $slot->reservation_exists)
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
