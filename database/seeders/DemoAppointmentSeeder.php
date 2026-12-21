<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DemoAppointmentSeeder extends Seeder
{
    private const string DEMO_PASSWORD = 'appointment-demo-password';
    private const int SLOT_DURATION_MINUTES = 60;
    private const int SLOT_COUNT = 4;

    public function run(): void
    {
        if (!app()->environment(['local', 'testing'])) {
            return;
        }

        DB::transaction(function (): void {
            $doctor = $this->seedUser('Dr. Avery Morgan', 'doctor@appointments.test', UserRole::Doctor);
            $doctor = User::query()->lockForUpdate()->findOrFail($doctor->getKey());
            $this->seedUser('Jamie Patel', 'patient@appointments.test', UserRole::Patient);
            $this->seedUser('Taylor Singh', 'second.patient@appointments.test', UserRole::Patient);
            $this->seedUser('Morgan Lee', 'receptionist@appointments.test', UserRole::Receptionist);

            $dayStartsAt = CarbonImmutable::tomorrow('UTC');
            $availabilityAlreadyExists = $doctor->availabilities()
                ->where('starts_at', '<', $dayStartsAt->addDay())
                ->where('ends_at', '>', $dayStartsAt)
                ->lockForUpdate()
                ->first(['id']) !== null;

            if ($availabilityAlreadyExists) {
                return;
            }

            $startsAt = $dayStartsAt->setTime(9, 0);
            $endsAt = $startsAt->addMinutes(self::SLOT_DURATION_MINUTES * self::SLOT_COUNT);
            $availability = $doctor->availabilities()->firstOrCreate(
                ['starts_at' => $startsAt],
                [
                    'ends_at' => $endsAt,
                    'slot_duration_minutes' => self::SLOT_DURATION_MINUTES,
                    'manual_day_starts_at' => $dayStartsAt,
                    'manual_day_ends_at' => $dayStartsAt->addDay(),
                ],
            );

            if (!$availability->wasRecentlyCreated) {
                return;
            }

            for ($slotStart = $startsAt; $slotStart < $endsAt; $slotStart = $slotEnd) {
                $slotEnd = $slotStart->addMinutes(self::SLOT_DURATION_MINUTES);

                $availability->slots()->create([
                    'doctor_id' => $doctor->getKey(),
                    'starts_at' => $slotStart,
                    'ends_at' => $slotEnd,
                ]);
            }
        });
    }

    private function seedUser(string $name, string $email, UserRole $role): User
    {
        $user = User::query()->firstOrCreate(
            ['email' => $email],
            ['name' => $name, 'role' => $role, 'password' => self::DEMO_PASSWORD],
        );

        if ($user->role !== $role) {
            throw new RuntimeException("The demo account {$email} already exists with a different role.");
        }

        return $user;
    }
}
