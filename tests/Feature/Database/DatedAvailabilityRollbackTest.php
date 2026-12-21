<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Appointment;
use App\Models\DoctorAvailability;
use App\Models\DoctorSlot;
use App\Models\DoctorWeeklyAvailability;
use App\Models\SlotReservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatedAvailabilityRollbackTest extends TestCase
{
    use DatabaseMigrations;

    public function test_backfill_preserves_legacy_utc_days_and_existing_reservations(): void
    {
        $start = CarbonImmutable::parse('2030-01-05 23:30:00', 'UTC');
        $legacy = DoctorAvailability::factory()->create([
            'starts_at' => $start, 'ends_at' => $start->addHours(2), 'slot_duration_minutes' => 60,
        ]);
        $slot = DoctorSlot::factory()->for($legacy, 'availability')->create([
            'starts_at' => $start, 'ends_at' => $start->addHour(),
        ]);
        $booking = Appointment::factory()->for($slot, 'slot')->create();
        $reservation = SlotReservation::factory()->for($booking)->create();
        $weekly = DoctorAvailability::factory()->create(['weekly_date' => '2030-01-06']);
        $lastDay = DoctorAvailability::factory()->create([
            'starts_at' => '9999-12-31 10:00:00', 'ends_at' => '9999-12-31 11:00:00',
        ]);
        DB::table('doctor_availabilities')->whereIn('id', [$legacy->id, $lastDay->id])
            ->update(['manual_day_starts_at' => null, 'manual_day_ends_at' => null]);

        $migration = require database_path('migrations/2026_12_21_031649_backfill_dated_availability_day_boundaries.php');
        $migration->up();
        $migration->up();

        self::assertSame('2030-01-05 00:00:00', $legacy->refresh()->manual_day_starts_at->toDateTimeString());
        self::assertSame('2030-01-07 00:00:00', $legacy->manual_day_ends_at->toDateTimeString());
        self::assertSame('9999-12-31 23:59:59', $lastDay->refresh()->manual_day_ends_at->toDateTimeString());
        self::assertNull($weekly->refresh()->manual_day_starts_at);
        self::assertSame($slot->id, $reservation->refresh()->doctor_slot_id);
        self::assertSame($slot->id, $booking->refresh()->doctor_slot_id);
    }

    public function test_rollback_leaves_both_utc_dates_editable_with_a_cross_midnight_booking(): void
    {
        $this->travelTo(CarbonImmutable::parse('2030-01-05 12:00:00', 'UTC'));
        $doctor = User::factory()->doctor()->create();
        DoctorWeeklyAvailability::factory()->for($doctor, 'doctor')->create(['timezone' => 'Asia/Kolkata']);
        $this->withToken($doctor->createToken('schedule')->plainTextToken);
        $this->saveWindow('2030-01-06', '05:00', '07:00');
        [$booked, $available] = DoctorSlot::query()->orderBy('starts_at')->get()->all();
        $booking = Appointment::factory()->for($booked, 'slot')->create();
        $reservation = SlotReservation::factory()->for($booking)->create();

        $migration = $this->calendarMigration();
        $migration->down();

        try {
            $firstDay = $this->legacyWindow('2030-01-05', $doctor);
            $secondDay = $this->legacyWindow('2030-01-06', $doctor);

            self::assertTrue($booked->refresh()->availability->is($firstDay));
            self::assertTrue($available->refresh()->availability->is($secondDay));
            self::assertSame('2030-01-05 23:30:00', $booked->starts_at->toDateTimeString());
            self::assertSame('2030-01-06 00:30:00', $booked->ends_at->toDateTimeString());
            self::assertSame('2030-01-06 00:30:00', $secondDay->starts_at->toDateTimeString());
            self::assertNull($available->withdrawn_at);
            self::assertSame($booked->id, $booking->refresh()->doctor_slot_id);
            self::assertSame($booked->id, $reservation->refresh()->doctor_slot_id);
            $this->assertDatabaseCount('doctor_slots', 2);
        } finally {
            $migration->up();
        }

        $this->putJson('/api/me/availability', ['timezone' => 'UTC', 'days' => []])->assertOk();
        $this->saveWindow('2030-01-05', '22:00', '23:00');
        $this->saveWindow('2030-01-06', '00:00', '02:00');
        self::assertSame($booked->id, $reservation->refresh()->doctor_slot_id);
        self::assertFalse(DoctorSlot::query()->whereNull('withdrawn_at')->where('starts_at', '2030-01-06 00:00:00')->exists());
    }

    public function test_rollback_keeps_existing_slots_when_two_local_overrides_share_one_utc_date(): void
    {
        $this->travelTo(CarbonImmutable::parse('2030-01-05 12:00:00', 'UTC'));
        $doctor = User::factory()->doctor()->create();
        $this->withToken($doctor->createToken('schedule')->plainTextToken);
        $this->saveWindow('2030-01-06', '09:00', '11:00');
        $this->putJson('/api/me/availability', ['timezone' => 'Asia/Kolkata', 'days' => []])->assertOk();
        $this->saveWindow('2030-01-07', '00:30', '02:30');

        $slotIds = DoctorSlot::query()->orderBy('id')->pluck('id')->all();
        $this->assertCount(4, $slotIds);

        $migration = $this->calendarMigration();
        $migration->down();

        try {
            $window = $this->legacyWindow('2030-01-06', $doctor);
            $this->assertDatabaseCount('doctor_availabilities', 1);
            self::assertSame($window->starts_at->addSecond()->toDateTimeString(), $window->ends_at->toDateTimeString());
            self::assertSame($slotIds, $window->slots()->whereNull('withdrawn_at')->orderBy('id')->pluck('id')->all());
        } finally {
            $migration->up();
        }
    }

    private function saveWindow(string $date, string $start, string $end): void
    {
        $this->putJson("/api/me/availability/dates/{$date}", [
            'start_time' => $start,
            'end_time' => $end,
            'slot_duration_minutes' => 60,
        ])->assertOk();
    }

    private function legacyWindow(string $date, User $doctor): DoctorAvailability
    {
        $day = CarbonImmutable::parse($date, 'UTC');
        $window = $doctor->availabilities()->whereNull('weekly_date')
            ->where('starts_at', '<', $day->addDay())->where('ends_at', '>', $day)->sole();

        self::assertTrue($window->starts_at->gte($day));
        self::assertTrue($window->ends_at->lte($day->addDay()));

        return $window;
    }

    private function calendarMigration(): Migration
    {
        return require database_path('migrations/2026_12_20_105823_preserve_dated_availability_calendar_boundaries.php');
    }
}
