<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Enums\Weekday;
use App\Models\DoctorSlot;
use App\Models\DoctorWeeklyAvailability;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class DoctorWeeklyAvailabilityService
{
    public function __construct(private readonly WeeklySlotProjector $weeklySlots)
    {
    }

    public function getForDoctor(User $doctor): DoctorWeeklyAvailability
    {
        return $doctor->weeklyAvailability()->firstOrFail();
    }

    /**
     * @param array<string, list<array{
     *     start_time: string, end_time: string, breaks?: list<array{start_time: string, end_time: string, label?: string}>
     * }>> $days
     */
    public function replace(
        User $doctor,
        string $timezone,
        int $slotDurationMinutes,
        array $days,
    ): DoctorWeeklyAvailability {
        $schedule = [];

        foreach (Weekday::values() as $weekday) {
            $schedule[$weekday] = array_map(
                static fn (array $window): array => $window + ['breaks' => []],
                $days[$weekday] ?? [],
            );
        }

        return DB::transaction(function () use ($doctor, $timezone, $slotDurationMinutes, $schedule): DoctorWeeklyAvailability {
            $lockedDoctor = User::query()
                ->where('role', UserRole::Doctor)
                ->lockForUpdate()
                ->findOrFail($doctor->getKey());

            $weeklyAvailability = $lockedDoctor->weeklyAvailability()->updateOrCreate([], [
                'timezone' => $timezone,
                'slot_duration_minutes' => $slotDurationMinutes,
                'days' => $schedule,
            ]);

            if ($weeklyAvailability->wasChanged(['timezone', 'slot_duration_minutes', 'days'])) {
                $this->withdrawStaleSlots($lockedDoctor, $weeklyAvailability, CarbonImmutable::now('UTC'));
            }

            return $weeklyAvailability;
        }, attempts: 3);
    }

    private function withdrawStaleSlots(User $doctor, DoctorWeeklyAvailability $schedule, CarbonImmutable $now): void
    {
        $weeklyDates = $doctor->availabilities()->whereNotNull('weekly_date')->pluck('weekly_date', 'id');
        $published = DoctorSlot::query()
            ->where('doctor_id', $doctor->getKey())
            ->whereIn('doctor_availability_id', $weeklyDates->keys())
            ->where('published_starts_at', '>', $now)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'doctor_availability_id', 'starts_at', 'ends_at']);
        $validByDate = [];
        $staleIds = [];

        foreach ($published as $slot) {
            $date = $weeklyDates->get($slot->doctor_availability_id);
            $validByDate[$date] ??= collect($this->weeklySlots->project($schedule, $date))
                ->mapWithKeys(static fn (array $candidate): array => [
                    $candidate['starts_at']->getTimestamp() => $candidate['ends_at']->getTimestamp(),
                ]);

            if ($validByDate[$date]->get($slot->starts_at->getTimestamp()) !== $slot->ends_at->getTimestamp()) {
                $staleIds[] = $slot->getKey();
            }
        }

        if ($staleIds !== []) {
            DoctorSlot::query()->whereKey($staleIds)->update(['withdrawn_at' => $now]);
        }
    }
}
