<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Appointment;
use App\Models\DoctorAvailability;
use App\Models\DoctorSlot;
use App\Models\SlotReservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WeeklyAvailabilityRollbackTest extends TestCase
{
    use DatabaseMigrations;

    public function test_rollback_preserves_both_bookings_when_manual_and_weekly_availability_share_a_start(): void
    {
        $doctor = User::factory()->doctor()->create();
        $startsAt = CarbonImmutable::parse('2030-01-06 10:00:00', 'UTC');
        $weekly = DoctorAvailability::factory()->for($doctor, 'doctor')->create([
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHours(2),
            'slot_duration_minutes' => 60,
            'weekly_date' => $startsAt->toDateString(),
        ]);
        $manual = DoctorAvailability::factory()->for($doctor, 'doctor')->create([
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHours(3),
            'slot_duration_minutes' => 30,
        ]);
        $weeklySlot = DoctorSlot::factory()->for($weekly, 'availability')->create([
            'withdrawn_at' => $startsAt->subDay(),
        ]);
        $manualSlot = DoctorSlot::factory()->for($manual, 'availability')->create([
            'starts_at' => $startsAt->addHour(),
        ]);
        $weeklyAppointment = Appointment::factory()->for($weeklySlot, 'slot')->create();
        $manualAppointment = Appointment::factory()->for($manualSlot, 'slot')->create();
        $weeklyReservation = SlotReservation::factory()->for($weeklyAppointment)->create();
        $manualReservation = SlotReservation::factory()->for($manualAppointment)->create();

        $this->rollbackWeeklyAvailability();

        self::assertFalse(Schema::hasColumn('doctor_availabilities', 'weekly_date'));
        self::assertFalse(Schema::hasColumn('doctor_availabilities', 'manual_starts_at'));
        self::assertTrue(Schema::hasIndex('doctor_availabilities', ['doctor_id', 'starts_at'], 'unique'));
        $this->assertDatabaseCount('doctor_availabilities', 1);
        $this->assertDatabaseHas('doctor_availabilities', [
            'id' => $manual->id,
            'doctor_id' => $doctor->id,
            'starts_at' => $startsAt->toDateTimeString(),
            'ends_at' => $manual->ends_at->toDateTimeString(),
            'slot_duration_minutes' => 30,
        ]);
        $this->assertDatabaseHas('doctor_slots', [
            ...$weeklySlot->getAttributes(),
            'doctor_availability_id' => $manual->id,
        ]);
        $this->assertDatabaseHas('doctor_slots', $manualSlot->getAttributes());

        $this->assertDatabaseHas('appointments', $weeklyAppointment->getAttributes());
        $this->assertDatabaseHas('appointments', $manualAppointment->getAttributes());
        $this->assertDatabaseHas('slot_reservations', $weeklyReservation->getAttributes());
        $this->assertDatabaseHas('slot_reservations', $manualReservation->getAttributes());
    }

    #[DataProvider('datedEdits')]
    public function test_both_utc_dates_remain_editable_with_cross_midnight_bookings_after_rollback(string $sundayStart): void
    {
        $this->travelTo(CarbonImmutable::parse('2030-01-05 12:00:00', 'UTC'));
        $doctor = User::factory()->doctor()->create();
        $startsAt = CarbonImmutable::parse('2030-01-05 23:30:00', 'UTC');
        $weekly = DoctorAvailability::factory()->for($doctor, 'doctor')->create([
            'weekly_date' => '2030-01-06',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHours(3),
            'slot_duration_minutes' => 60,
        ]);
        $crossing = DoctorSlot::factory()->for($weekly, 'availability')->create();
        $unbooked = DoctorSlot::factory()->for($weekly, 'availability')->create(['starts_at' => $startsAt->addHour()]);
        $later = DoctorSlot::factory()->for($weekly, 'availability')->create(['starts_at' => $startsAt->addHours(2)]);
        $crossingBooking = Appointment::factory()->for($crossing, 'slot')->create();
        $laterBooking = Appointment::factory()->for($later, 'slot')->create();
        $crossingReservation = SlotReservation::factory()->for($crossingBooking)->create();
        $laterReservation = SlotReservation::factory()->for($laterBooking)->create();

        $this->rollbackWeeklyAvailability();

        $this->assertDatabaseCount('doctor_availabilities', 2);
        $this->assertDatabaseCount('doctor_slots', 3);
        $this->assertDatabaseHas('doctor_slots', [
            'id' => $crossing->id,
            'starts_at' => '2030-01-05 23:30:00',
            'ends_at' => '2030-01-06 00:30:00',
            'withdrawn_at' => null,
        ]);
        $saturday = $crossing->refresh()->availability;
        $sunday = $later->refresh()->availability;
        self::assertSame('2030-01-05', $saturday->starts_at->toDateString());
        self::assertSame('2030-01-06', $sunday->starts_at->toDateString());
        self::assertSame($sunday->id, $unbooked->refresh()->doctor_availability_id);

        $this->withToken($doctor->createToken('availability-rollback')->plainTextToken);
        $this->putJson('/api/me/availability/dates/2030-01-05', [
            'start_time' => '21:00',
            'end_time' => '23:00',
            'slot_duration_minutes' => 60,
        ])->assertOk()->assertJsonPath('data.id', $saturday->id);
        $this->putJson('/api/me/availability/dates/2030-01-06', [
            'start_time' => $sundayStart,
            'end_time' => '04:00',
            'slot_duration_minutes' => 60,
        ])->assertOk()->assertJsonPath('data.id', $sunday->id);

        $sundayPublished = DoctorSlot::query()->where('doctor_id', $doctor->id)
            ->where('published_starts_at', '>=', '2030-01-06 00:00:00')->sole();
        self::assertSame('2030-01-06 03:00:00', $sundayPublished->starts_at->toDateTimeString());
        $this->assertDatabaseHas('appointments', $crossingBooking->getAttributes());
        $this->assertDatabaseHas('appointments', $laterBooking->getAttributes());
        $this->assertDatabaseHas('slot_reservations', $crossingReservation->getAttributes());
        $this->assertDatabaseHas('slot_reservations', $laterReservation->getAttributes());
    }

    /** @return array<string, array{string}> */
    public static function datedEdits(): array
    {
        return [
            'during the crossing interval' => ['00:00'],
            'after the crossing interval' => ['01:00'],
        ];
    }

    public function test_legacy_slot_inserts_cannot_publish_over_a_cross_midnight_reservation_after_rollback(): void
    {
        $doctor = User::factory()->doctor()->create();
        $startsAt = CarbonImmutable::parse('2030-01-05 23:30:00', 'UTC');
        $midnight = $startsAt->addMinutes(30);
        $weekly = DoctorAvailability::factory()->for($doctor, 'doctor')->create([
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHour(),
            'slot_duration_minutes' => 60,
            'weekly_date' => $midnight->toDateString(),
        ]);
        $sunday = DoctorAvailability::factory()->for($doctor, 'doctor')->create([
            'starts_at' => $midnight,
            'ends_at' => $midnight->addHours(3),
            'slot_duration_minutes' => 60,
        ]);
        $crossing = DoctorSlot::factory()->for($weekly, 'availability')->create([
            'withdrawn_at' => $startsAt->subDay(),
        ]);
        $appointment = Appointment::factory()->for($crossing, 'slot')->create();
        $reservation = SlotReservation::factory()->for($appointment)->create();

        $this->rollbackWeeklyAvailability();

        $slotAttributes = ['doctor_id' => $doctor->id, 'doctor_availability_id' => $sunday->id];
        DoctorSlot::query()->insert([
            [...$slotAttributes, 'starts_at' => $midnight, 'ends_at' => $midnight->addHour()],
            [...$slotAttributes, 'starts_at' => $crossing->ends_at, 'ends_at' => $crossing->ends_at->addHour()],
        ]);

        $this->assertDatabaseHas('doctor_slots', [
            ...$slotAttributes,
            'starts_at' => $midnight->toDateTimeString(),
            'published_starts_at' => null,
        ]);
        $this->assertDatabaseHas('doctor_slots', [
            ...$slotAttributes,
            'starts_at' => $crossing->ends_at->toDateTimeString(),
            'published_starts_at' => $crossing->ends_at->toDateTimeString(),
        ]);
        $this->assertDatabaseHas('doctor_slots', [
            'id' => $crossing->id,
            'starts_at' => $startsAt->toDateTimeString(),
            'ends_at' => $crossing->ends_at->toDateTimeString(),
            'withdrawn_at' => $crossing->withdrawn_at->toDateTimeString(),
        ]);
        $this->assertDatabaseHas('appointments', $appointment->getAttributes());
        $this->assertDatabaseHas('slot_reservations', $reservation->getAttributes());
    }

    private function rollbackWeeklyAvailability(): void
    {
        $this->artisan('migrate:rollback', [
            '--path' => 'database/migrations/2026_12_19_175752_add_weekly_date_to_doctor_availabilities_table.php',
        ])->assertSuccessful();
    }
}
