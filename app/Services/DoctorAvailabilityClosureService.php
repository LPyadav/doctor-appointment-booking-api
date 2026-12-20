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
    public function __construct(
        private readonly DoctorAvailabilityService $availability,
        private readonly DoctorCalendar $calendar,
    ) {
    }

    /** @return LengthAwarePaginator<int, DoctorAvailabilityClosure> */
    public function listForDoctor(User $doctor): LengthAwarePaginator
    {
        return $doctor->availabilityClosures()->orderBy('closed_on')->paginate(50);
    }

    public function closeDate(User $doctor, string $date): DoctorAvailabilityClosure
    {
        return DB::transaction(function () use ($doctor, $date): DoctorAvailabilityClosure {
            $lockedDoctor = $this->lockDoctor($doctor);
            $existing = $lockedDoctor->availabilityClosures()->where('closed_on', $date)->first();

            if ($existing !== null) {
                return $existing;
            }

            $timezone = $this->calendar->timezone($lockedDoctor);
            $now = CarbonImmutable::now('UTC');
            [$startsAt, $endsAt] = $this->calendar->dayBounds($date, $timezone);

            if ($date < $now->setTimezone($timezone)->toDateString()) {
                throw ValidationException::withMessages(['date' => "Choose today or a future date in the doctor's timezone."]);
            }

            $closure = $lockedDoctor->availabilityClosures()->create([
                'closed_on' => $date,
                'timezone' => $timezone,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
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
