<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Enums\Weekday;
use App\Models\DoctorWeeklyAvailability;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class DoctorWeeklyAvailabilityService
{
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

            return $lockedDoctor->weeklyAvailability()->updateOrCreate([], [
                'timezone' => $timezone,
                'slot_duration_minutes' => $slotDurationMinutes,
                'days' => $schedule,
            ]);
        }, attempts: 3);
    }
}
