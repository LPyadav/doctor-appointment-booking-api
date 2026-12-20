<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Models\DoctorAvailabilityClosure;
use App\Models\DoctorSlot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DoctorAvailabilityClosureService
{
    public function __construct(private readonly DoctorAvailabilityService $availability)
    {
    }

    /** @return LengthAwarePaginator<int, DoctorAvailabilityClosure> */
    public function listForDoctor(User $doctor): LengthAwarePaginator
    {
        return $doctor->availabilityClosures()->orderBy('closed_on')->paginate(50);
    }

    public function closeDate(User $doctor, string $date): DoctorAvailabilityClosure
    {
        $nextDate = CarbonImmutable::parse($date, 'UTC')->addDay();

        if ($nextDate->year > 9999) {
            throw ValidationException::withMessages(['date' => 'Choose a date before 9999-12-31.']);
        }

        return DB::transaction(function () use ($doctor, $date, $nextDate): DoctorAvailabilityClosure {
            $lockedDoctor = $this->lockDoctor($doctor);
            $existing = $lockedDoctor->availabilityClosures()->where('closed_on', $date)->first();

            if ($existing !== null) {
                return $existing;
            }

            $timezone = $lockedDoctor->weeklyAvailability()->value('timezone') ?? 'UTC';
            $now = CarbonImmutable::now('UTC');
            $startsAt = CarbonImmutable::parse($date, $timezone)->startOfDay();

            if ($startsAt->toDateString() !== $date) {
                throw ValidationException::withMessages(['date' => "The date does not exist in the doctor's timezone."]);
            }

            if ($date < $now->setTimezone($timezone)->toDateString()) {
                throw ValidationException::withMessages(['date' => "Choose today or a future date in the doctor's timezone."]);
            }

            $closure = $lockedDoctor->availabilityClosures()->create([
                'closed_on' => $date,
                'timezone' => $timezone,
                'starts_at' => $startsAt->utc(),
                'ends_at' => CarbonImmutable::parse($nextDate->toDateString(), $timezone)->startOfDay()->utc(),
            ]);

            $this->withdrawSlots($closure, $now);

            return $closure;
        }, attempts: 3);
    }

    public function reopenDate(User $doctor, string $date): void
    {
        DB::transaction(function () use ($doctor, $date): void {
            $lockedDoctor = $this->lockDoctor($doctor);
            $closure = $lockedDoctor->availabilityClosures()->where('closed_on', $date)->firstOrFail();
            $closure->delete();

            $this->availability->reconcileAfterClosureRemoval($lockedDoctor, $closure, CarbonImmutable::now('UTC'));
        }, attempts: 3);
    }

    private function lockDoctor(User $doctor): User
    {
        return User::query()->where('role', UserRole::Doctor)->lockForUpdate()->findOrFail($doctor->getKey());
    }

    private function withdrawSlots(DoctorAvailabilityClosure $closure, CarbonImmutable $now): void
    {
        $slotIds = DoctorSlot::query()->where('doctor_id', $closure->doctor_id)
            ->where('published_starts_at', '>', $now)
            ->where('published_starts_at', '<', $closure->ends_at)
            ->where('ends_at', '>', $closure->starts_at)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');

        if ($slotIds->isNotEmpty()) {
            DoctorSlot::query()->whereKey($slotIds->all())->update(['withdrawn_at' => $now]);
        }
    }
}
