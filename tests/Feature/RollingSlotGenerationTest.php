<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\DoctorAvailability;
use App\Models\DoctorSlot;
use App\Models\DoctorWeeklyAvailability;
use App\Models\SlotReservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use TypeError;

class RollingSlotGenerationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string COMMAND = 'availability:generate-rolling-slots';

    protected function setUp(): void
    {
        parent::setUp();

        config(['availability.rolling_window_days' => 2]);
        $this->travelTo(CarbonImmutable::parse('2030-01-06 00:00:00', 'UTC'));
    }

    public function test_laravel_schedules_rolling_slot_generation_hourly_with_shared_locks(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())->first(
            static fn (Event $event): bool => str_contains($event->command ?? '', self::COMMAND),
        );

        self::assertInstanceOf(Event::class, $event);
        self::assertSame('0 * * * *', $event->expression);
        self::assertTrue($event->withoutOverlapping);
        self::assertTrue($event->onOneServer);
    }

    public function test_each_doctor_gets_their_local_window_and_slots_after_the_current_time(): void
    {
        config(['availability.rolling_window_days' => '2']);

        $losAngeles = DoctorWeeklyAvailability::factory()->create([
            'timezone' => 'America/Los_Angeles',
            'days' => [
                'saturday' => [['start_time' => '16:00', 'end_time' => '18:00']],
                'sunday' => [['start_time' => '09:00', 'end_time' => '10:00']],
                'monday' => [['start_time' => '09:00', 'end_time' => '10:00']],
            ],
        ]);
        $kolkata = DoctorWeeklyAvailability::factory()->create([
            'timezone' => 'Asia/Kolkata',
            'days' => [
                'sunday' => [[
                    'start_time' => '05:30',
                    'end_time' => '08:30',
                    'breaks' => [['start_time' => '07:30', 'end_time' => '08:30']],
                ]],
                'monday' => [['start_time' => '10:00', 'end_time' => '11:00']],
                'tuesday' => [['start_time' => '10:00', 'end_time' => '11:00']],
            ],
        ]);

        $this->generate(4);

        self::assertSame(['2030-01-06 01:00:00', '2030-01-06 17:00:00'], $this->slotStartsFor($losAngeles));
        self::assertSame(['2030-01-06 01:00:00', '2030-01-07 04:30:00'], $this->slotStartsFor($kolkata));
        self::assertSame(['2030-01-05', '2030-01-06'], $losAngeles->doctor->availabilities()
            ->orderBy('weekly_date')->pluck('weekly_date')->all());
        self::assertSame(['2030-01-06', '2030-01-07'], $kolkata->doctor->availabilities()
            ->orderBy('weekly_date')->pluck('weekly_date')->all());
        $this->assertDatabaseCount('doctor_slots', 4);
    }

    public function test_repeated_runs_keep_existing_bookings_and_advance_the_window_without_duplicates(): void
    {
        $morning = [['start_time' => '10:00', 'end_time' => '11:00']];
        DoctorWeeklyAvailability::factory()->create([
            'timezone' => 'UTC',
            'days' => ['sunday' => $morning, 'monday' => $morning, 'tuesday' => $morning],
        ]);

        $this->generate(2);
        [$sunday, $monday] = DoctorSlot::query()->orderBy('starts_at')->get()->all();
        $appointment = Appointment::factory()->for($monday, 'slot')->create();
        $reservation = SlotReservation::factory()->for($appointment)->create();

        $this->generate(0);
        self::assertSame([$sunday->id, $monday->id], DoctorSlot::query()->orderBy('starts_at')->get()->modelKeys());

        $this->travelTo(CarbonImmutable::parse('2030-01-07 00:00:00', 'UTC'));
        $this->generate(1);

        $this->assertDatabaseCount('doctor_slots', 3);
        $this->assertDatabaseCount('doctor_availabilities', 3);
        $this->assertDatabaseHas('doctor_slots', ['id' => $monday->id, 'withdrawn_at' => null]);
        $this->assertDatabaseHas('doctor_slots', ['published_starts_at' => '2030-01-08 10:00:00']);
        $this->assertDatabaseHas('appointments', $appointment->getAttributes());
        $this->assertDatabaseHas('slot_reservations', $reservation->getAttributes());
    }

    public function test_a_dated_override_takes_precedence_inside_the_rolling_window(): void
    {
        $morning = [['start_time' => '10:00', 'end_time' => '11:00']];
        $schedule = DoctorWeeklyAvailability::factory()->create([
            'timezone' => 'UTC',
            'days' => ['sunday' => $morning, 'monday' => $morning],
        ]);
        $noon = CarbonImmutable::parse('2030-01-06 12:00:00', 'UTC');
        $manual = DoctorAvailability::factory()->for($schedule->doctor, 'doctor')->create([
            'starts_at' => $noon,
            'ends_at' => $noon->addHour(),
            'slot_duration_minutes' => 60,
        ]);
        $manualSlot = DoctorSlot::factory()->for($manual, 'availability')->create();

        $this->generate(1);

        self::assertSame(['2030-01-06 12:00:00', '2030-01-07 10:00:00'], $this->slotStartsFor($schedule));
        $this->assertDatabaseHas('doctor_slots', ['id' => $manualSlot->id, 'withdrawn_at' => null]);
    }

    public function test_closed_days_doctors_without_schedules_and_patients_do_not_publish_slots(): void
    {
        config(['availability.rolling_window_days' => 1]);
        User::factory()->doctor()->create();
        DoctorWeeklyAvailability::factory()->for(User::factory(), 'doctor')->create();
        DoctorWeeklyAvailability::factory()->create([
            'days' => ['monday' => [['start_time' => '10:00', 'end_time' => '11:00']]],
        ]);

        $this->generate(0);

        $this->assertDatabaseCount('doctor_availabilities', 0);
        $this->assertDatabaseCount('doctor_slots', 0);
    }

    #[DataProvider('invalidWindowSettings')]
    public function test_an_invalid_window_fails_without_publishing_slots(int|float|bool|string $windowDays): void
    {
        config(['availability.rolling_window_days' => $windowDays]);
        DoctorWeeklyAvailability::factory()->create();

        $this->artisan(self::COMMAND)
            ->expectsOutput('The rolling slot window must be a positive integer.')
            ->assertFailed();

        $this->assertDatabaseCount('doctor_availabilities', 0);
        $this->assertDatabaseCount('doctor_slots', 0);
    }

    /** @return array<string, array{int|float|bool|string}> */
    public static function invalidWindowSettings(): array
    {
        return [
            'true boolean' => [true],
            'false boolean' => [false],
            'zero' => [0],
            'negative integer' => [-1],
            'float' => [1.0],
            'fractional string' => ['1.5'],
            'nonnumeric string' => ['unlimited'],
        ];
    }

    public function test_a_failed_doctor_window_rolls_back_and_does_not_stop_other_doctors(): void
    {
        Exceptions::fake();
        $morning = [['start_time' => '10:00', 'end_time' => '11:00']];
        $invalid = DoctorWeeklyAvailability::factory()->create([
            'timezone' => 'UTC',
            'days' => ['sunday' => $morning, 'monday' => [['start_time' => '10:00', 'end_time' => null]]],
        ]);
        $valid = DoctorWeeklyAvailability::factory()->create(['timezone' => 'UTC', 'days' => ['sunday' => $morning]]);

        $this->artisan(self::COMMAND)
            ->expectsOutput("Could not generate slots for doctor {$invalid->doctor_id}.")
            ->expectsOutput('Published 1 new slot(s).')
            ->assertFailed();

        Exceptions::assertReported(TypeError::class);
        $this->assertDatabaseMissing('doctor_availabilities', ['doctor_id' => $invalid->doctor_id]);
        $this->assertDatabaseMissing('doctor_slots', ['doctor_id' => $invalid->doctor_id]);
        self::assertSame(['2030-01-06 10:00:00'], $this->slotStartsFor($valid));
    }

    private function generate(int $expected): void
    {
        $this->artisan(self::COMMAND)->expectsOutput("Published {$expected} new slot(s).")->assertSuccessful();
    }

    /** @return list<string> */
    private function slotStartsFor(DoctorWeeklyAvailability $schedule): array
    {
        return DoctorSlot::query()->where('doctor_id', $schedule->doctor_id)->whereNull('withdrawn_at')
            ->orderBy('starts_at')->get()->map(static fn (DoctorSlot $slot): string => $slot->starts_at->toDateTimeString())
            ->all();
    }
}
