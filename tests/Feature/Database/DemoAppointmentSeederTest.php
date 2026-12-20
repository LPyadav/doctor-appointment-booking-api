<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\UserRole;
use App\Models\DoctorSlot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoAppointmentSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class DemoAppointmentSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_it_creates_demo_accounts_and_a_future_schedule(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 14:00:00', 'UTC'));
        $this->seed();

        $doctor = User::query()->where('email', 'doctor@appointments.test')->firstOrFail();
        $availability = $doctor->availabilities()->sole();
        $slots = $availability->slots()->orderBy('starts_at')->get();

        self::assertSame(UserRole::Doctor, $doctor->role);
        self::assertTrue(Hash::check('appointment-demo-password', $doctor->password));
        $this->assertDatabaseHas('users', [
            'email' => 'patient@appointments.test',
            'role' => UserRole::Patient->value,
        ]);
        $this->assertDatabaseHas('users', [
            'email' => 'second.patient@appointments.test',
            'role' => UserRole::Patient->value,
        ]);
        $this->assertDatabaseHas('users', [
            'email' => 'receptionist@appointments.test',
            'role' => UserRole::Receptionist->value,
        ]);
        $this->assertDatabaseCount('doctor_receptionists', 0);
        self::assertSame(60, $availability->slot_duration_minutes);
        self::assertSame('2026-12-21 09:00:00', $availability->starts_at->toDateTimeString());
        self::assertSame('2026-12-21 13:00:00', $availability->ends_at->toDateTimeString());
        self::assertCount(4, $slots);
        self::assertSame(['09:00', '10:00', '11:00', '12:00'], $slots->map(
            static fn (DoctorSlot $slot): string => $slot->starts_at->format('H:i'),
        )->all());
        self::assertSame('13:00', $slots->last()->ends_at->format('H:i'));
    }

    public function test_reseeding_does_not_duplicate_accounts_or_slots(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 14:00:00', 'UTC'));
        $this->seed();
        $this->seed();

        $this->assertDatabaseCount('users', 4);
        $this->assertDatabaseCount('doctor_availabilities', 1);
        $this->assertDatabaseCount('doctor_slots', 4);
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_reseeding_preserves_an_edited_availability_window_and_removed_slots(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 14:00:00', 'UTC'));
        $this->seed();
        $doctor = User::query()->where('email', 'doctor@appointments.test')->firstOrFail();
        $availability = $doctor->availabilities()->sole();
        $revisedEndsAt = $availability->starts_at->addHour();
        $availability->update(['ends_at' => $revisedEndsAt]);
        $availability->slots()->where('starts_at', '>=', $revisedEndsAt)->delete();

        $this->seed();

        $this->assertDatabaseCount('doctor_availabilities', 1);
        $this->assertDatabaseCount('doctor_slots', 1);
        self::assertSame('10:00', $availability->refresh()->ends_at->format('H:i'));
        self::assertSame('09:00', $availability->slots()->sole()->starts_at->format('H:i'));
    }

    public function test_the_seeder_rejects_a_demo_email_that_belongs_to_a_different_role(): void
    {
        User::factory()->doctor()->create(['email' => 'patient@appointments.test']);

        try {
            $this->seed();
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The demo account patient@appointments.test already exists with a different role.',
                $exception->getMessage(),
            );
            $this->assertDatabaseCount('users', 1);
            $this->assertDatabaseCount('doctor_availabilities', 0);
            $this->assertDatabaseCount('doctor_slots', 0);

            return;
        }

        self::fail('The demo seeder accepted an account with the wrong role.');
    }

    public function test_demo_accounts_and_slots_are_not_seeded_in_production(): void
    {
        $this->assertDatabaseCount('users', 0);
        $originalEnvironment = $this->app->environment();
        $this->app->instance('env', 'production');

        try {
            (new DemoAppointmentSeeder())->run();
        } finally {
            $this->app->instance('env', $originalEnvironment);
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('doctor_slots', 0);
    }
}
