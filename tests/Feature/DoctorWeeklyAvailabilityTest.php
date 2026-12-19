<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\Weekday;
use App\Models\DoctorAvailability;
use App\Models\DoctorSlot;
use App\Models\DoctorWeeklyAvailability;
use App\Models\User;
use Database\Seeders\DemoAppointmentSeeder;
use Database\Seeders\DoctorWeeklyAvailabilitySeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DoctorWeeklyAvailabilityTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string URL = '/api/me/availability';

    public function test_a_doctor_can_reload_the_schedule_they_saved(): void
    {
        $doctor = User::factory()->doctor()->create();
        $this->authenticate($doctor);

        $saved = $this->putJson(self::URL, [
            'timezone' => 'Asia/Kolkata',
            'slot_duration_minutes' => 45,
            'days' => [
                'sunday' => [[
                    'start_time' => '10:00',
                    'end_time' => '17:00',
                    'breaks' => [['start_time' => '13:00', 'end_time' => '14:00', 'label' => 'Lunch']],
                ]],
            ],
        ])->assertOk();

        Auth::forgetGuards();

        $this->getJson(self::URL)
            ->assertOk()
            ->assertExactJson($saved->json());
        $this->assertDatabaseCount('doctor_weekly_availabilities', 1);
    }

    public function test_the_read_endpoint_uses_the_signed_in_doctor_instead_of_a_supplied_doctor_id(): void
    {
        $doctor = User::factory()->doctor()->create();
        $ownSchedule = DoctorWeeklyAvailability::factory()->for($doctor, 'doctor')->create();
        $otherSchedule = DoctorWeeklyAvailability::factory()->create(['timezone' => 'UTC']);
        $this->authenticate($doctor);

        $this->getJson(self::URL.'?doctor_id='.$otherSchedule->doctor_id)
            ->assertOk()
            ->assertJsonPath('data.id', $ownSchedule->getKey())
            ->assertJsonPath('data.doctor_id', $doctor->getKey())
            ->assertJsonPath('data.timezone', 'Asia/Kolkata');
    }

    public function test_reading_without_a_saved_schedule_returns_not_found_without_creating_it(): void
    {
        $doctor = User::factory()->doctor()->create();
        DoctorWeeklyAvailability::factory()->create();
        $this->authenticate($doctor);

        $this->getJson(self::URL)->assertNotFound();

        $this->assertDatabaseMissing('doctor_weekly_availabilities', ['doctor_id' => $doctor->getKey()]);
        $this->assertDatabaseCount('doctor_weekly_availabilities', 1);
    }

    public function test_guests_and_patients_cannot_read_weekly_schedules(): void
    {
        $schedule = DoctorWeeklyAvailability::factory()->create();
        $url = self::URL.'?doctor_id='.$schedule->doctor_id;

        $this->getJson($url)->assertUnauthorized();

        $this->authenticate(User::factory()->create());
        $this->getJson($url)->assertForbidden();
    }

    public function test_a_doctor_can_configure_all_seven_days_with_split_sunday_hours_and_breaks(): void
    {
        $doctor = User::factory()->doctor()->create();
        $days = array_fill_keys(Weekday::values(), [['start_time' => '09:00', 'end_time' => '17:00']]);
        $days['sunday'] = [
            [
                'start_time' => '10:00',
                'end_time' => '17:00',
                'breaks' => [
                    ['start_time' => '13:00', 'end_time' => '14:00', 'label' => 'Lunch'],
                    ['start_time' => '15:00', 'end_time' => '15:30', 'label' => 'Afternoon break'],
                ],
            ],
            ['start_time' => '18:00', 'end_time' => '20:00'],
        ];
        $this->authenticate($doctor);

        $response = $this->putJson(self::URL, [
            'timezone' => 'Asia/Kolkata',
            'slot_duration_minutes' => 45,
            'days' => $days,
        ])->assertOk()
            ->assertJsonPath('data.doctor_id', $doctor->getKey())
            ->assertJsonPath('data.timezone', 'Asia/Kolkata')
            ->assertJsonPath('data.slot_duration_minutes', 45)
            ->assertJsonCount(7, 'data.days')
            ->assertJsonPath('data.days.sunday.0.breaks', $days['sunday'][0]['breaks'])
            ->assertJsonPath('data.days.sunday.1.start_time', '18:00')
            ->assertJsonPath('data.days.sunday.1.breaks', []);

        $schedule = $doctor->weeklyAvailability()->sole();
        self::assertSame($response->json('data.id'), $schedule->getKey());
        self::assertEquals($response->json('data.days'), $schedule->days);
        self::assertSame(45, $schedule->slot_duration_minutes);
        $this->assertDatabaseCount('doctor_slots', 0);
    }

    public function test_saving_a_new_template_replaces_only_the_authenticated_doctors_week(): void
    {
        $doctor = User::factory()->doctor()->create();
        $existing = DoctorWeeklyAvailability::factory()->for($doctor, 'doctor')->create();
        $other = DoctorWeeklyAvailability::factory()->create();
        $otherDays = $other->days;
        $this->authenticate($doctor);

        $payload = [
            'doctor_id' => $other->doctor_id,
            'timezone' => 'UTC',
            'days' => ['monday' => [['start_time' => '09:00', 'end_time' => '12:00']]],
        ];

        for ($save = 0; $save < 2; $save++) {
            $this->putJson(self::URL, $payload)->assertOk()
                ->assertJsonPath('data.id', $existing->getKey())
                ->assertJsonPath('data.doctor_id', $doctor->getKey())
                ->assertJsonPath('data.timezone', 'UTC')
                ->assertJsonPath('data.slot_duration_minutes', 60)
                ->assertJsonPath('data.days.monday.0.start_time', '09:00')
                ->assertJsonPath('data.days.sunday', []);
        }

        $this->assertDatabaseCount('doctor_weekly_availabilities', 2);
        self::assertSame([], $existing->refresh()->days['sunday']);
        self::assertEquals($otherDays, $other->refresh()->days);
        self::assertSame('Asia/Kolkata', $other->timezone);
    }

    public function test_the_doctor_can_close_all_days_without_changing_dated_slots(): void
    {
        $doctor = User::factory()->doctor()->create();
        DoctorWeeklyAvailability::factory()->for($doctor, 'doctor')->create();
        $datedAvailability = DoctorAvailability::factory()->for($doctor, 'doctor')->create();
        $slot = DoctorSlot::factory()->for($datedAvailability, 'availability')->create();
        $this->authenticate($doctor);

        $response = $this->putJson(self::URL, ['timezone' => 'UTC', 'days' => []])->assertOk();

        self::assertEquals(array_fill_keys(Weekday::values(), []), $response->json('data.days'));
        self::assertNull($slot->refresh()->withdrawn_at);
        self::assertSame($datedAvailability->getKey(), $slot->doctor_availability_id);
        $this->assertDatabaseCount('doctor_slots', 1);
        $this->assertDatabaseCount('doctor_weekly_availabilities', 1);
    }

    public function test_adjacent_working_windows_and_breaks_are_valid(): void
    {
        $this->authenticate(User::factory()->doctor()->create());
        $days = ['sunday' => [
            ['start_time' => '08:00', 'end_time' => '12:00'],
            [
                'start_time' => '12:00',
                'end_time' => '17:00',
                'breaks' => [
                    ['start_time' => '12:00', 'end_time' => '12:30'],
                    ['start_time' => '12:30', 'end_time' => '13:00', 'label' => 'Lunch'],
                    ['start_time' => '16:30', 'end_time' => '17:00'],
                ],
            ],
        ]];

        $this->putJson(self::URL, ['timezone' => 'UTC', 'days' => $days])->assertOk()
            ->assertJsonPath('data.days.sunday.1.breaks', $days['sunday'][1]['breaks']);
    }

    public function test_guests_and_patients_cannot_save_a_weekly_schedule(): void
    {
        $payload = ['timezone' => 'UTC', 'days' => []];
        $this->putJson(self::URL, $payload)->assertUnauthorized();

        $this->authenticate(User::factory()->create());
        $this->putJson(self::URL, $payload)->assertForbidden();

        $this->assertDatabaseCount('doctor_weekly_availabilities', 0);
    }

    #[DataProvider('invalidSchedules')]
    public function test_invalid_schedules_leave_the_existing_week_unchanged(array $payload, string $field): void
    {
        $doctor = User::factory()->doctor()->create();
        $schedule = DoctorWeeklyAvailability::factory()->for($doctor, 'doctor')->create();
        $originalDays = $schedule->days;
        $this->authenticate($doctor);

        $this->putJson(self::URL, $payload)->assertUnprocessable()->assertJsonValidationErrors($field);

        self::assertEquals($originalDays, $schedule->refresh()->days);
        self::assertSame('Asia/Kolkata', $schedule->timezone);
        self::assertSame(60, $schedule->slot_duration_minutes);
        $this->assertDatabaseCount('doctor_weekly_availabilities', 1);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidSchedules(): array
    {
        $window = ['start_time' => '10:00', 'end_time' => '17:00'];
        $sunday = static fn (array $windows): array => ['timezone' => 'UTC', 'days' => ['sunday' => $windows]];

        return [
            'unknown timezone' => [['timezone' => 'Unknown/City', 'days' => []], 'timezone'],
            'missing days' => [['timezone' => 'UTC'], 'days'],
            'unknown weekday' => [['timezone' => 'UTC', 'days' => ['someday' => [$window]]], 'days'],
            'zero duration' => [array_replace($sunday([$window]), ['slot_duration_minutes' => 0]), 'slot_duration_minutes'],
            'windows must be a list' => [$sunday($window), 'days.sunday'],
            'invalid time format' => [$sunday([['start_time' => '10:65', 'end_time' => '17:00']]), 'days.sunday.0.start_time'],
            'overnight window' => [$sunday([['start_time' => '22:00', 'end_time' => '02:00']]), 'days.sunday.0.end_time'],
            'overlapping windows' => [
                $sunday([['start_time' => '11:00', 'end_time' => '13:00'], $window]),
                'days.sunday.0.start_time',
            ],
            'reversed break' => [
                $sunday([$window + ['breaks' => [['start_time' => '14:00', 'end_time' => '13:00']]]]),
                'days.sunday.0.breaks.0.end_time',
            ],
            'break before working hours' => [
                $sunday([$window + ['breaks' => [['start_time' => '09:30', 'end_time' => '10:30']]]]),
                'days.sunday.0.breaks.0',
            ],
            'break after working hours' => [
                $sunday([$window + ['breaks' => [['start_time' => '16:30', 'end_time' => '17:30']]]]),
                'days.sunday.0.breaks.0',
            ],
            'overlapping breaks' => [
                $sunday([$window + ['breaks' => [
                    ['start_time' => '13:30', 'end_time' => '14:30'],
                    ['start_time' => '13:00', 'end_time' => '14:00'],
                ]]]),
                'days.sunday.0.breaks.0.start_time',
            ],
        ];
    }

    public function test_the_optional_demo_seeder_preserves_existing_weekly_settings(): void
    {
        $this->seed(DemoAppointmentSeeder::class);
        $this->seed(DoctorWeeklyAvailabilitySeeder::class);
        $schedule = DoctorWeeklyAvailability::query()->sole();
        self::assertSame('doctor@appointments.test', $schedule->doctor->email);
        self::assertSame('Lunch', $schedule->days['sunday'][0]['breaks'][0]['label']);

        $schedule->update(['timezone' => 'UTC']);
        $this->seed(DoctorWeeklyAvailabilitySeeder::class);

        $this->assertDatabaseCount('doctor_weekly_availabilities', 1);
        self::assertSame('UTC', $schedule->refresh()->timezone);
    }

    public function test_the_database_allows_only_one_weekly_template_per_doctor(): void
    {
        $doctor = User::factory()->doctor()->create();
        DoctorWeeklyAvailability::factory()->for($doctor, 'doctor')->create();

        $this->expectException(UniqueConstraintViolationException::class);

        DoctorWeeklyAvailability::factory()->for($doctor, 'doctor')->create();
    }

    private function authenticate(User $user): void
    {
        Auth::forgetGuards();
        $this->withToken($user->createToken('weekly-availability')->plainTextToken);
    }
}
