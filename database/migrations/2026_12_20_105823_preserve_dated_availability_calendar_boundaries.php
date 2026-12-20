<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('doctor_availabilities', function (Blueprint $table): void {
            $table->dateTime('manual_day_starts_at')->nullable();
            $table->dateTime('manual_day_ends_at')->nullable();
            $table->index(['doctor_id', 'manual_day_starts_at'], 'doctor_manual_day_lookup');
        });
    }

    public function down(): void
    {
        $hasWeeklyDate = Schema::hasColumn('doctor_availabilities', 'weekly_date');

        DB::transaction(function () use ($hasWeeklyDate): void {
            $doctors = DB::table('doctor_availabilities')->whereNotNull('manual_day_starts_at')
                ->select('doctor_id')->distinct()
                ->lazyById(column: 'doctor_id');

            foreach ($doctors as $doctor) {
                $this->restoreUtcWindows((int) $doctor->doctor_id, $hasWeeklyDate);
            }
        });

        Schema::table('doctor_availabilities', function (Blueprint $table): void {
            $table->dropIndex('doctor_manual_day_lookup');
            $table->dropColumn(['manual_day_starts_at', 'manual_day_ends_at']);
        });
    }

    private function restoreUtcWindows(int $doctorId, bool $hasWeeklyDate): void
    {
        $windows = DB::table('doctor_availabilities')->where('doctor_id', $doctorId)
            ->when($hasWeeklyDate, static fn (Builder $query): Builder => $query->whereNull('weekly_date'))
            ->orderBy('id');
        $windowsByDate = [];
        $datesByWindow = [];

        foreach ((clone $windows)->get() as $window) {
            $start = CarbonImmutable::parse($window->starts_at, 'UTC')->startOfDay();
            $end = CarbonImmutable::parse($window->ends_at, 'UTC');

            for ($day = $start; $day->lt($end); $day = $day->addDay()) {
                $date = $day->toDateString();
                $windowsByDate[$date][] = $window;
                $datesByWindow[$window->id][] = $date;
            }
        }

        $dates = [];
        foreach ($windowsByDate as $date => $dayWindows) {
            foreach ($dayWindows as $window) {
                if ($window->manual_day_starts_at !== null
                    && (count($dayWindows) > 1 || count($datesByWindow[$window->id]) > 1)) {
                    $dates[] = $date;
                    break;
                }
            }
        }

        $affectedWindows = [];
        $legacyIds = [];
        for ($index = 0; $index < count($dates); $index++) {
            $date = $dates[$index];
            if (isset($legacyIds[$date])) {
                continue;
            }

            $legacyIds[$date] = $this->writeUtcWindow($doctorId, $date, $windowsByDate[$date]);

            foreach ($windowsByDate[$date] as $window) {
                if (!isset($affectedWindows[$window->id])) {
                    $affectedWindows[$window->id] = true;
                    array_push($dates, ...$datesByWindow[$window->id]);
                }
            }
        }

        if ($affectedWindows === []) {
            return;
        }

        $windowIds = array_keys($affectedWindows);
        $slots = DB::table('doctor_slots')->whereIntegerInRaw('doctor_availability_id', $windowIds);
        $slotDates = (clone $slots)->selectRaw('DATE(starts_at) AS slot_date')->distinct()->pluck('slot_date');

        foreach ($slotDates as $date) {
            $day = CarbonImmutable::parse($date, 'UTC');
            $legacyIds[$date] ??= $this->existingUtcWindow($date, $windowsByDate[$date] ?? [])->id
                ?? $this->writeUtcWindow($doctorId, $date, []);

            (clone $slots)->whereBetween('starts_at', [$day, $day->endOfDay()])
                ->update(['doctor_availability_id' => $legacyIds[$date]]);
        }

        (clone $windows)->whereIntegerInRaw('id', array_diff($windowIds, $legacyIds))->delete();
    }

    /** @param list<stdClass> $windows */
    private function existingUtcWindow(string $date, array $windows): ?stdClass
    {
        return collect($windows)->first(static fn (stdClass $window): bool => str_starts_with($window->starts_at, $date));
    }

    /** @param list<stdClass> $windows */
    private function writeUtcWindow(int $doctorId, string $date, array $windows): int
    {
        $day = CarbonImmutable::parse($date, 'UTC');
        $existing = $this->existingUtcWindow($date, $windows);
        [$start, $end, $duration] = $this->legacyWindowBounds($day, $windows, $existing);
        $attributes = [
            'starts_at' => $start,
            'ends_at' => $end,
            'slot_duration_minutes' => $duration,
            'updated_at' => CarbonImmutable::now('UTC'),
        ];

        if ($existing !== null) {
            DB::table('doctor_availabilities')->where('id', $existing->id)->update($attributes);

            return (int) $existing->id;
        }

        return (int) DB::table('doctor_availabilities')->insertGetId([
            ...$attributes,
            'doctor_id' => $doctorId,
            'created_at' => $attributes['updated_at'],
        ]);
    }

    /**
     * Keep complete slots on their original grid when one UTC window can represent the day.
     * A closed window keeps ambiguous days editable while existing slots retain their IDs and publication state.
     *
     * @param list<stdClass> $windows
     * @return array{CarbonImmutable, CarbonImmutable, int}
     */
    private function legacyWindowBounds(CarbonImmutable $day, array $windows, ?stdClass $existing): array
    {
        if (count($windows) === 1) {
            $window = $windows[0];
            $start = CarbonImmutable::parse($window->starts_at, 'UTC');
            $end = min(CarbonImmutable::parse($window->ends_at, 'UTC'), $day->addDay());
            $duration = (int) $window->slot_duration_minutes;
            $seconds = $duration * 60;
            $offset = max(0, $day->getTimestamp() - $start->getTimestamp());
            $start = $start->addSeconds(intdiv($offset + $seconds - 1, $seconds) * $seconds);

            if ($start->addMinutes($duration)->lte($end)) {
                return [$start, $end, $duration];
            }
        }

        $start = $existing === null ? $day : CarbonImmutable::parse($existing->starts_at, 'UTC');

        return [$start, $start->addSecond(), 1];
    }
};
