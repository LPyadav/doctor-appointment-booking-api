<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\DoctorAvailability;
use App\Models\DoctorAvailabilityClosure;
use App\Models\DoctorSlot;
use App\Models\DoctorWeeklyAvailability;
use App\Models\SlotReservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DoctorAvailabilityClosureTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string SUNDAY = '2030-01-06';
    private const string CLOSURE_URL = '/api/me/availability/closures/'.self::SUNDAY;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2030-01-05 12:00:00', 'UTC'));
    }

    public function test_a_doctor_can_close_a_local_date_and_retry_without_affecting_another_doctor(): void
    {
        $windows = ['sunday' => [['start_time' => '05:00', 'end_time' => '07:00']]];
        $schedule = DoctorWeeklyAvailability::factory()->create(['days' => $windows]);
        $other = DoctorWeeklyAvailability::factory()->create(['days' => $windows]);
        config(['availability.rolling_window_days' => 2]);
        $this->artisan('availability:generate-rolling-slots')->expectsOutput('Published 4 new slot(s).')->assertSuccessful();

        $this->authenticate($schedule->doctor);
        $closed = $this->putJson(self::CLOSURE_URL, ['doctor_id' => $other->doctor_id, 'date' => '2030-01-07'])
            ->assertCreated()
            ->assertJsonPath('data.doctor_id', $schedule->doctor_id)
            ->assertJsonPath('data.date', self::SUNDAY)
            ->assertJsonPath('data.timezone', 'Asia/Kolkata')
            ->assertJsonPath('data.starts_at', '2030-01-05T18:30:00+00:00')
            ->assertJsonPath('data.ends_at', '2030-01-06T18:30:00+00:00');

        $this->putJson(self::CLOSURE_URL)->assertOk()->assertJsonPath('data.id', $closed->json('data.id'));
        $this->assertDatabaseCount('doctor_availability_closures', 1);
        $this->assertDatabaseCount('doctor_slots', 4);
        self::assertSame([], $this->publishedStarts($schedule->doctor));
        self::assertSame(['2030-01-05 23:30:00', '2030-01-06 00:30:00'], $this->publishedStarts($other->doctor));
    }

    public function test_the_rolling_generator_skips_a_closed_date_and_publishes_the_next_open_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2030-01-06 00:00:00', 'UTC'));
        config(['availability.rolling_window_days' => 2]);
        $hours = [['start_time' => '10:00', 'end_time' => '11:00']];
        $schedule = DoctorWeeklyAvailability::factory()->create(['days' => ['sunday' => $hours, 'monday' => $hours]]);
        $firstMidnight = CarbonImmutable::parse(self::SUNDAY, 'Asia/Kolkata')->utc();
        DoctorAvailabilityClosure::factory()->for($schedule->doctor, 'doctor')->create([
            'closed_on' => self::SUNDAY,
            'timezone' => 'Asia/Kolkata',
            'starts_at' => $firstMidnight,
            'ends_at' => $firstMidnight->addDay(),
        ]);

        $this->artisan('availability:generate-rolling-slots')->expectsOutput('Published 1 new slot(s).')->assertSuccessful();
        $this->artisan('availability:generate-rolling-slots')->expectsOutput('Published 0 new slot(s).')->assertSuccessful();

        $this->assertDatabaseMissing('doctor_availabilities', ['doctor_id' => $schedule->doctor_id, 'weekly_date' => self::SUNDAY]);
        self::assertSame(['2030-01-07 04:30:00'], $this->publishedStarts($schedule->doctor));
        $this->assertDatabaseCount('doctor_slots', 1);
    }

    public function test_manual_dated_availability_respects_a_closure_on_the_same_local_day(): void
    {
        $schedule = DoctorWeeklyAvailability::factory()->create();
        $this->authenticate($schedule->doctor);
        $this->putJson(self::CLOSURE_URL)->assertCreated();

        $this->putJson('/api/me/availability/dates/2030-01-06', [
            'start_time' => '05:00',
            'end_time' => '07:00',
            'slot_duration_minutes' => 60,
        ])->assertOk();
        $this->putJson('/api/me/availability/dates/2030-01-07', [
            'start_time' => '00:00',
            'end_time' => '02:00',
            'slot_duration_minutes' => 60,
        ])->assertOk();

        self::assertSame(['2030-01-06 18:30:00', '2030-01-06 19:30:00'], $this->publishedStarts($schedule->doctor));
        $this->assertDatabaseCount('doctor_slots', 2);
    }

    #[DataProvider('releaseActions')]
    public function test_closing_a_date_preserves_the_booking_and_its_release_does_not_reopen_the_slot(string $action): void
    {
        config(['availability.rolling_window_days' => 3]);
        $hours = [['start_time' => '10:00', 'end_time' => '11:00']];
        $schedule = DoctorWeeklyAvailability::factory()->create([
            'timezone' => 'UTC',
            'days' => ['sunday' => $hours, 'monday' => $hours],
        ]);
        $this->artisan('availability:generate-rolling-slots')->expectsOutput('Published 2 new slot(s).')->assertSuccessful();
        [$source, $target] = DoctorSlot::query()->orderBy('starts_at')->get()->all();
        $patient = User::factory()->create();
        $appointment = Appointment::factory()->for($patient, 'patient')->for($source, 'slot')->create();
        $reservation = SlotReservation::factory()->for($appointment)->create();
        $reference = $appointment->booking_reference;

        $this->authenticate($schedule->doctor);
        $this->putJson(self::CLOSURE_URL)->assertCreated();

        self::assertSame(AppointmentStatus::Scheduled, $appointment->refresh()->status);
        self::assertSame($reference, $appointment->booking_reference);
        $this->assertDatabaseHas('slot_reservations', ['id' => $reservation->id, 'doctor_slot_id' => $source->id]);
        self::assertNotNull($source->refresh()->withdrawn_at);

        $this->authenticate($patient);
        $this->postJson('/api/appointments', ['doctor_slot_id' => $source->id])->assertConflict();
        $payload = $action === 'cancel' ? ['reason' => 'Plans changed.'] : ['target_slot_id' => $target->id];
        $this->postJson("/api/appointments/{$appointment->id}/{$action}", $payload)
            ->assertOk()->assertJsonPath('data.booking_reference', $reference);

        if ($action === 'cancel') {
            self::assertSame(AppointmentStatus::Cancelled, $appointment->refresh()->status);
            $this->assertDatabaseCount('slot_reservations', 0);
        } else {
            $this->assertDatabaseHas('slot_reservations', ['id' => $reservation->id, 'doctor_slot_id' => $target->id]);
        }

        $this->artisan('availability:generate-rolling-slots')->expectsOutput('Published 0 new slot(s).')->assertSuccessful();
        self::assertSame(['2030-01-07 10:00:00'], $this->publishedStarts($schedule->doctor));
        $this->assertDatabaseCount('doctor_slots', 2);
    }

    /** @return array<string, array{string}> */
    public static function releaseActions(): array
    {
        return ['cancel' => ['cancel'], 'reschedule' => ['reschedule']];
    }

    public function test_guests_and_patients_cannot_close_a_date(): void
    {
        $this->putJson(self::CLOSURE_URL)->assertUnauthorized();
        $this->authenticate(User::factory()->create());
        $this->putJson(self::CLOSURE_URL)->assertForbidden();
        $this->assertDatabaseCount('doctor_availability_closures', 0);
    }

    public function test_invalid_dates_and_dates_in_the_doctor_local_past_are_rejected(): void
    {
        $this->travelTo(CarbonImmutable::parse('2030-01-05 20:00:00', 'UTC'));
        $schedule = DoctorWeeklyAvailability::factory()->create();
        $this->authenticate($schedule->doctor);

        $this->putJson('/api/me/availability/closures/2030-02-30')->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->putJson('/api/me/availability/closures/2030-01-05')->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->assertDatabaseCount('doctor_availability_closures', 0);
        $this->putJson(self::CLOSURE_URL)->assertCreated();
    }

    public function test_a_date_with_an_unrepresentable_next_day_is_rejected_without_saving_a_closure(): void
    {
        $doctor = User::factory()->doctor()->create();
        $startsAt = CarbonImmutable::parse('9999-12-31 10:00:00', 'UTC');
        $availability = DoctorAvailability::factory()->for($doctor, 'doctor')->create([
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHour(),
            'slot_duration_minutes' => 60,
        ]);
        $slot = DoctorSlot::factory()->for($availability, 'availability')->create();
        $this->authenticate($doctor);

        $this->putJson('/api/me/availability/closures/9999-12-31')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');

        $this->assertDatabaseCount('doctor_availability_closures', 0);
        $this->assertDatabaseHas('doctor_slots', [
            'id' => $slot->id,
            'published_starts_at' => $startsAt->toDateTimeString(),
            'withdrawn_at' => null,
        ]);
    }

    public function test_the_date_before_the_boundary_can_still_be_closed(): void
    {
        $this->authenticate(User::factory()->doctor()->create());

        $this->putJson('/api/me/availability/closures/9999-12-30')
            ->assertCreated()
            ->assertJsonPath('data.starts_at', '9999-12-30T00:00:00+00:00')
            ->assertJsonPath('data.ends_at', '9999-12-31T00:00:00+00:00');
    }

    public function test_a_doctor_without_a_weekly_schedule_closes_the_utc_date(): void
    {
        $doctor = User::factory()->doctor()->create();
        $this->authenticate($doctor);

        $this->putJson(self::CLOSURE_URL)->assertCreated()
            ->assertJsonPath('data.timezone', 'UTC')
            ->assertJsonPath('data.starts_at', '2030-01-06T00:00:00+00:00')
            ->assertJsonPath('data.ends_at', '2030-01-07T00:00:00+00:00');
    }

    public function test_a_daylight_saving_closure_keeps_its_saved_boundaries_when_the_timezone_changes(): void
    {
        $schedule = DoctorWeeklyAvailability::factory()->create(['timezone' => 'America/New_York']);
        $this->authenticate($schedule->doctor);
        $path = '/api/me/availability/closures/2030-03-10';
        $closure = $this->putJson($path)->assertCreated()
            ->assertJsonPath('data.starts_at', '2030-03-10T05:00:00+00:00')
            ->assertJsonPath('data.ends_at', '2030-03-11T04:00:00+00:00');

        $this->putJson('/api/me/availability', ['timezone' => 'UTC', 'days' => []])->assertOk();
        $this->putJson($path)->assertOk()
            ->assertJsonPath('data.id', $closure->json('data.id'))
            ->assertJsonPath('data.timezone', 'America/New_York')
            ->assertJsonPath('data.starts_at', '2030-03-10T05:00:00+00:00')
            ->assertJsonPath('data.ends_at', '2030-03-11T04:00:00+00:00');
    }

    private function authenticate(User $user): void
    {
        Auth::forgetGuards();
        $this->withToken($user->createToken('availability-closure')->plainTextToken);
    }

    /** @return list<string> */
    private function publishedStarts(User $doctor): array
    {
        return DoctorSlot::query()->where('doctor_id', $doctor->id)->whereNull('withdrawn_at')
            ->orderBy('starts_at')->get()
            ->map(static fn (DoctorSlot $slot): string => $slot->starts_at->toDateTimeString())->all();
    }
}
