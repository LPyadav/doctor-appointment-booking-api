<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\DoctorAvailability;
use App\Models\DoctorSlot;
use App\Models\SlotReservation;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AppointmentIntegrityTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_mysql_uses_utc_for_the_application_session(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            self::markTestSkipped('This test verifies a MySQL session setting.');
        }

        self::assertSame('+00:00', DB::scalar('SELECT @@SESSION.time_zone'));
    }

    public function test_a_new_appointment_receives_a_unique_booking_reference_and_a_reservation(): void
    {
        [$firstSlot, $secondSlot] = $this->slots();

        $firstAppointment = $this->reserve($firstSlot);
        $secondAppointment = $this->reserve($secondSlot);

        self::assertIsInt($firstAppointment->getKey());
        self::assertTrue(Str::isUlid($firstAppointment->booking_reference));
        self::assertNotSame($firstAppointment->booking_reference, $secondAppointment->booking_reference);
        self::assertSame(AppointmentStatus::Scheduled, $firstAppointment->status);
        self::assertTrue($firstAppointment->reservation->slot->is($firstSlot));
    }

    public function test_the_database_rejects_a_second_reservation_for_the_same_slot(): void
    {
        [$slot] = $this->slots();
        $originalAppointment = $this->reserve($slot);

        try {
            DB::transaction(fn (): Appointment => $this->reserve($slot));
            self::fail('The database accepted a second reservation for one slot.');
        } catch (UniqueConstraintViolationException) {
            $this->assertDatabaseCount('appointments', 1);
            $this->assertDatabaseCount('slot_reservations', 1);
            self::assertTrue($slot->fresh()->reservation->appointment->is($originalAppointment));
        }
    }

    public function test_a_reservation_must_match_the_appointments_slot(): void
    {
        [$originalSlot, $wrongSlot] = $this->slots();
        $appointment = Appointment::factory()->for($originalSlot, 'slot')->create();

        $this->expectException(QueryException::class);

        $appointment->reservation()->create(['doctor_slot_id' => $wrongSlot->getKey()]);
    }

    public function test_the_database_rejects_a_duplicate_booking_reference(): void
    {
        [$firstSlot, $secondSlot] = $this->slots();
        $existingAppointment = $this->reserve($firstSlot);

        $this->expectException(UniqueConstraintViolationException::class);

        Appointment::factory()->for($secondSlot, 'slot')->create([
            'booking_reference' => $existingAppointment->booking_reference,
        ]);
    }

    public function test_reservations_have_independent_unique_indexes_for_slot_and_appointment(): void
    {
        $uniqueIndexes = array_filter(
            Schema::getIndexes('slot_reservations'),
            static fn (array $index): bool => $index['unique'],
        );

        $uniqueColumns = array_column($uniqueIndexes, 'columns');

        self::assertContains(['doctor_slot_id'], $uniqueColumns);
        self::assertContains(['appointment_id'], $uniqueColumns);
    }

    public function test_published_slots_cannot_duplicate_a_doctors_start_time(): void
    {
        [$slot] = $this->slots();

        $this->expectException(UniqueConstraintViolationException::class);

        $slot->availability->slots()->create([
            'doctor_id' => $slot->doctor_id,
            'starts_at' => $slot->starts_at,
            'ends_at' => $slot->ends_at,
        ]);
    }

    public function test_a_withdrawn_slot_can_keep_its_id_when_a_replacement_uses_the_same_start_time(): void
    {
        [$slot] = $this->slots();
        $slot->withdrawn_at = now();
        $slot->save();

        $replacement = $slot->availability->slots()->create([
            'doctor_id' => $slot->doctor_id,
            'starts_at' => $slot->starts_at,
            'ends_at' => $slot->ends_at,
        ]);

        self::assertNotSame($slot->getKey(), $replacement->getKey());
        self::assertNull($slot->refresh()->published_starts_at);
        self::assertNotNull($replacement->refresh()->published_starts_at);
    }

    public function test_a_slot_cannot_use_another_doctors_availability(): void
    {
        [$slot] = $this->slots();
        $otherDoctor = User::factory()->doctor()->create();

        $this->expectException(QueryException::class);

        $slot->availability->slots()->create([
            'doctor_id' => $otherDoctor->getKey(),
            'starts_at' => $slot->starts_at,
            'ends_at' => $slot->ends_at,
        ]);
    }

    public function test_updating_the_slot_moves_the_reservation_and_preserves_the_booking_reference(): void
    {
        [$originalSlot, $targetSlot] = $this->slots();
        $appointment = $this->reserve($originalSlot);
        $reference = $appointment->booking_reference;

        $appointment->update(['doctor_slot_id' => $targetSlot->getKey()]);

        self::assertNull($originalSlot->fresh()->reservation);
        self::assertTrue($targetSlot->fresh()->reservation->appointment->is($appointment));
        self::assertSame($reference, $appointment->fresh()->booking_reference);
    }

    public function test_a_conflicting_slot_change_preserves_both_reservations(): void
    {
        [$originalSlot, $targetSlot] = $this->slots();
        $appointment = $this->reserve($originalSlot);
        $targetAppointment = $this->reserve($targetSlot);

        try {
            DB::transaction(fn (): bool => $appointment->update(['doctor_slot_id' => $targetSlot->getKey()]));
            self::fail('The database moved a reservation to an occupied slot.');
        } catch (QueryException) {
            self::assertTrue($appointment->fresh()->slot->is($originalSlot));
            self::assertTrue($originalSlot->fresh()->reservation->appointment->is($appointment));
            self::assertTrue($targetSlot->fresh()->reservation->appointment->is($targetAppointment));
        }
    }

    public function test_releasing_a_cancelled_appointments_slot_preserves_history_and_allows_a_new_reservation(): void
    {
        [$slot] = $this->slots();
        $cancelledAppointment = $this->reserve($slot);

        DB::transaction(function () use ($cancelledAppointment): void {
            $cancelledAppointment->update([
                'status' => AppointmentStatus::Cancelled,
                'cancelled_at' => now(),
                'cancellation_reason' => 'Schedule changed.',
            ]);
            $cancelledAppointment->reservation()->delete();
        });

        $newAppointment = $this->reserve($slot);

        self::assertSame(AppointmentStatus::Cancelled, $cancelledAppointment->fresh()->status);
        self::assertSame('Schedule changed.', $cancelledAppointment->fresh()->cancellation_reason);
        self::assertTrue($slot->fresh()->reservation->appointment->is($newAppointment));
        $this->assertDatabaseCount('appointments', 2);
        $this->assertDatabaseCount('slot_reservations', 1);
    }

    /** @return array{DoctorSlot, DoctorSlot} */
    private function slots(): array
    {
        $availability = DoctorAvailability::factory()->create();
        $slots = DoctorSlot::factory()->for($availability, 'availability');

        return [
            $slots->create(),
            $slots->create(['starts_at' => $availability->starts_at->addMinutes(30)]),
        ];
    }

    private function reserve(DoctorSlot $slot): Appointment
    {
        $appointment = Appointment::factory()->for($slot, 'slot')->create();
        SlotReservation::factory()->for($appointment)->create();

        return $appointment;
    }
}
