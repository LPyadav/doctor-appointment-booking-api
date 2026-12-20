<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('doctor_availabilities', function (Blueprint $table): void {
            $table->date('weekly_date')->nullable();
            $table->dateTime('manual_starts_at')
                ->nullable()
                ->virtualAs('case when weekly_date is null then starts_at else null end');
            $table->unique(['doctor_id', 'weekly_date']);
            $table->unique(['doctor_id', 'manual_starts_at']);
        });
        Schema::table('doctor_availabilities', function (Blueprint $table): void {
            $table->dropUnique(['doctor_id', 'starts_at']);
        });

        DB::unprepared('DROP TRIGGER IF EXISTS guard_legacy_slot_publication');
    }

    public function down(): void
    {
        $this->guardLegacySlotPublication();
        $this->restoreDatedAvailabilities();

        // Reestablish the original constraint before dropping the source markers.
        Schema::table('doctor_availabilities', function (Blueprint $table): void {
            $table->unique(['doctor_id', 'starts_at']);
        });
        Schema::table('doctor_availabilities', function (Blueprint $table): void {
            $table->dropUnique(['doctor_id', 'manual_starts_at']);
            $table->dropUnique(['doctor_id', 'weekly_date']);
        });
        Schema::table('doctor_availabilities', function (Blueprint $table): void {
            $table->dropColumn(['manual_starts_at', 'weekly_date']);
        });
    }

    /**
     * The dated editor in the older API only checks reservations that start on the edited UTC date.
     */
    private function guardLegacySlotPublication(): void
    {
        $overlapsEarlierReservation = <<<'SQL'
            NEW.withdrawn_at IS NULL AND EXISTS (
                SELECT 1
                FROM doctor_slots AS booked_slot
                INNER JOIN slot_reservations AS reservation ON reservation.doctor_slot_id = booked_slot.id
                WHERE booked_slot.doctor_id = NEW.doctor_id
                    AND booked_slot.starts_at < DATE(NEW.starts_at)
                    AND booked_slot.ends_at > NEW.starts_at
            )
            SQL;

        match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => DB::unprepared(<<<SQL
                CREATE TRIGGER IF NOT EXISTS guard_legacy_slot_publication
                BEFORE INSERT ON doctor_slots FOR EACH ROW
                BEGIN
                    IF {$overlapsEarlierReservation} THEN
                        SET NEW.withdrawn_at = UTC_TIMESTAMP();
                    END IF;
                END
                SQL),
            'sqlite' => DB::unprepared(<<<SQL
                CREATE TRIGGER IF NOT EXISTS guard_legacy_slot_publication
                AFTER INSERT ON doctor_slots FOR EACH ROW
                WHEN {$overlapsEarlierReservation}
                BEGIN
                    UPDATE doctor_slots SET withdrawn_at = CURRENT_TIMESTAMP WHERE id = NEW.id;
                END
                SQL),
            default => throw new RuntimeException('Legacy slot publication requires MySQL or SQLite.'),
        };
    }

    private function restoreDatedAvailabilities(): void
    {
        DB::transaction(function (): void {
            $doctors = DB::table('doctor_availabilities')
                ->whereNotNull('weekly_date')
                ->select('doctor_id')
                ->distinct()
                ->lazyById(column: 'doctor_id');

            foreach ($doctors as $doctor) {
                $this->moveWeeklySlotsToDatedAvailability((int) $doctor->doctor_id);
            }
        });
    }

    private function moveWeeklySlotsToDatedAvailability(int $doctorId): void
    {
        $weekly = DB::table('doctor_availabilities')->where('doctor_id', $doctorId)->whereNotNull('weekly_date');
        $slots = DB::table('doctor_slots')->where('doctor_id', $doctorId)
            ->whereIn('doctor_availability_id', (clone $weekly)->select('id'));
        $dates = (clone $slots)->selectRaw('DATE(starts_at) AS slot_date')->distinct()->pluck('slot_date');

        foreach ($dates as $date) {
            $day = CarbonImmutable::parse($date, 'UTC');
            $startsAt = $day->toDateTimeString();
            $nextDay = $day->addDay()->toDateTimeString();
            $availabilityId = DB::table('doctor_availabilities')->where('doctor_id', $doctorId)
                ->whereNull('weekly_date')
                ->where('starts_at', '>=', $startsAt)
                ->where('starts_at', '<', $nextDay)
                ->orderBy('starts_at')
                ->value('id');

            $availabilityId ??= $this->createClosedDatedWindow($doctorId, $day);

            (clone $slots)->where('starts_at', '>=', $startsAt)->where('starts_at', '<', $nextDay)
                ->update(['doctor_availability_id' => $availabilityId]);
        }

        $weekly->delete();
    }

    /**
     * Keep the day's legacy window editable without letting the older API generate slots across weekly breaks.
     */
    private function createClosedDatedWindow(int $doctorId, CarbonImmutable $day): int
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        return DB::table('doctor_availabilities')->insertGetId([
            'doctor_id' => $doctorId,
            'starts_at' => $day->toDateTimeString(),
            'ends_at' => $day->addSecond()->toDateTimeString(),
            'slot_duration_minutes' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
};
