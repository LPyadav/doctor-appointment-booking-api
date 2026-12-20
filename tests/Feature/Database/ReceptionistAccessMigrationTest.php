<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\SlotReservation;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class ReceptionistAccessMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_upgrading_and_rolling_back_preserves_existing_users_bookings_and_tokens(): void
    {
        $migration = $this->receptionistMigration();
        $migration->down();

        try {
            $appointment = Appointment::factory()->create();
            $reservation = SlotReservation::factory()->for($appointment)->create();
            $doctor = $appointment->slot->doctor;
            $token = $appointment->patient->createToken('existing-patient')->accessToken;

            $migration->up();
            self::assertTrue(Schema::hasTable('doctor_receptionists'));
            self::assertSame(UserRole::Doctor, $doctor->refresh()->role);
            self::assertSame(UserRole::Patient, $appointment->patient->refresh()->role);
            $this->assertModelExists($appointment);
            $this->assertModelExists($reservation);
            $this->assertModelExists($token);

            $migration->down();
            self::assertFalse(Schema::hasTable('doctor_receptionists'));
            $this->assertModelExists($appointment);
            $this->assertModelExists($reservation);
            $this->assertModelExists($token);
        } finally {
            if (!Schema::hasTable('doctor_receptionists')) {
                $migration->up();
            }
        }
    }

    public function test_rollback_refuses_to_remove_access_while_receptionist_accounts_exist(): void
    {
        $doctor = User::factory()->doctor()->create();
        $receptionist = User::factory()->receptionist()->create();
        $doctor->receptionists()->attach($receptionist);

        try {
            $this->receptionistMigration()->down();
            self::fail('The migration rolled back while a receptionist account existed.');
        } catch (RuntimeException $exception) {
            self::assertSame('Cannot roll back receptionist access while receptionist accounts exist.', $exception->getMessage());
            $this->assertDatabaseHas('doctor_receptionists', [
                'doctor_id' => $doctor->id,
                'receptionist_id' => $receptionist->id,
            ]);
            self::assertSame(UserRole::Receptionist, $receptionist->refresh()->role);
        } finally {
            $receptionist->delete();
        }
    }

    private function receptionistMigration(): Migration
    {
        return require database_path('migrations/2026_12_20_071549_allow_receptionist_appointment_access.php');
    }
}
