<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\AttendeeRelationship;
use App\Enums\BookingFor;
use App\Models\Appointment;
use App\Models\DoctorSlot;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class AppointmentAttendeeMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_existing_bookings_and_reservations_are_preserved_with_a_self_default(): void
    {
        $patient = User::factory()->create();
        $slot = DoctorSlot::factory()->create();
        $migration = $this->attendeeMigration();
        $migration->down();

        try {
            $booking = [
                'patient_id' => $patient->id,
                'doctor_slot_id' => $slot->id,
                'booking_reference' => (string) Str::ulid(),
            ];
            $appointmentId = DB::table('appointments')->insertGetId($booking);
            $reservation = ['appointment_id' => $appointmentId, 'doctor_slot_id' => $slot->id];
            DB::table('slot_reservations')->insert($reservation);

            $migration->up();

            $this->assertDatabaseHas('appointments', [
                'id' => $appointmentId,
                ...$booking,
                'booked_for' => 'self',
                'attendee_name' => null,
                'attendee_relationship' => null,
            ]);
            $this->assertDatabaseHas('slot_reservations', $reservation);
        } finally {
            if (!Schema::hasColumn('appointments', 'booked_for')) {
                $migration->up();
            }
        }
    }

    public function test_schema_rollback_preserves_existing_other_attendee_details(): void
    {
        $appointment = Appointment::factory()->create([
            'booked_for' => BookingFor::Other,
            'attendee_name' => 'Asha Patel',
            'attendee_relationship' => AttendeeRelationship::Friend,
        ]);
        $migration = $this->attendeeMigration();

        try {
            $migration->down();
            self::fail('The migration rolled back with an existing other-person booking.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Cannot roll back booking attendee details while bookings for other people exist.',
                $exception->getMessage(),
            );
            $this->assertDatabaseHas('appointments', [
                'id' => $appointment->id,
                'booked_for' => 'other',
                'attendee_name' => 'Asha Patel',
                'attendee_relationship' => 'friend',
            ]);
        } finally {
            $appointment->delete();

            if (!Schema::hasColumn('appointments', 'booked_for')) {
                $migration->up();
            }
        }
    }

    private function attendeeMigration(): Migration
    {
        return require database_path('migrations/2026_12_20_075929_add_booking_attendee_details_to_appointments.php');
    }
}
