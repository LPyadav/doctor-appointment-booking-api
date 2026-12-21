<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\DoctorAvailability;
use App\Models\DoctorSlot;
use App\Models\DoctorWeeklyAvailability;
use App\Models\SlotReservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DoctorAvailabilityTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string DATE = '2030-01-06';
    private const string URL = '/api/me/availability/dates/'.self::DATE;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2030-01-05 12:00:00', 'UTC'));
    }

    public function test_a_dated_window_uses_the_doctors_local_day_across_utc_midnight(): void
    {
        $schedule = DoctorWeeklyAvailability::factory()->create(['timezone' => 'Asia/Kolkata']);
        $this->withToken($schedule->doctor->createToken('schedule')->plainTextToken);

        $first = $this->putJson(self::URL, $this->window(start: '05:00', end: '07:00'))
            ->assertOk()->assertJsonPath('data.date', self::DATE)
            ->assertJsonPath('data.starts_at', '2030-01-05T23:30:00+00:00')
            ->assertJsonPath('data.ends_at', '2030-01-06T01:30:00+00:00');
        $this->putJson(self::URL, $this->window(start: '05:00', end: '07:00'))
            ->assertOk()->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertDatabaseCount('doctor_slots', 2);
        $this->assertDatabaseHas('doctor_availabilities', [
            'id' => $first->json('data.id'),
            'manual_day_starts_at' => '2030-01-05 18:30:00',
            'manual_day_ends_at' => '2030-01-06 18:30:00',
        ]);
    }

    #[DataProvider('releasesOnAnOverlappingDatedDay')]
    public function test_releasing_a_slot_preserves_other_slots_when_dated_days_overlap(string $action, bool $withdrawSource): void
    {
        $doctor = User::factory()->doctor()->create();
        $patient = User::factory()->create();
        $doctorToken = $doctor->createToken('schedule')->plainTextToken;
        $patientToken = $patient->createToken('bookings')->plainTextToken;
        $this->withToken($doctorToken);

        $this->putJson(self::URL, $this->window('20:00', '22:00'))->assertOk();
        $otherWindowIds = DoctorSlot::query()->where('doctor_id', $doctor->id)->orderBy('id')->pluck('id')->all();
        $this->putJson('/api/me/availability', ['timezone' => 'Asia/Kolkata', 'days' => []])->assertOk();
        $this->putJson(self::URL, $this->window('13:30', '15:30'))->assertOk();

        Auth::forgetGuards();
        $this->withToken($patientToken);
        $listing = "/api/doctors/{$doctor->id}/slots?date=".self::DATE;
        [$source, $target] = $this->getJson($listing)->assertOk()->assertJsonCount(2, 'data')->json('data');
        $booking = $this->postJson('/api/appointments', ['doctor_slot_id' => $source['id']])
            ->assertCreated()->json('data');

        if ($withdrawSource) {
            Auth::forgetGuards();
            $this->withToken($doctorToken);
            $this->putJson(self::URL, $this->window('14:30', '15:30'))->assertOk();
            $this->putJson(self::URL, $this->window('13:30', '15:30'))->assertOk();
            self::assertNotNull(DoctorSlot::query()->findOrFail($source['id'])->withdrawn_at);
        }

        Auth::forgetGuards();
        $this->withToken($patientToken);
        $payload = $action === 'cancel' ? ['reason' => 'Plans changed.'] : ['target_slot_id' => $target['id']];
        $this->postJson("/api/appointments/{$booking['id']}/{$action}", $payload)
            ->assertOk()->assertJsonPath('data.booking_reference', $booking['booking_reference']);

        $available = $this->getJson($listing)->assertOk()
            ->assertJsonCount($action === 'cancel' ? 2 : 1, 'data')
            ->assertJsonPath('data.0.starts_at', $source['starts_at'])->json('data');

        if ($withdrawSource) {
            self::assertNotSame($source['id'], $available[0]['id']);
        } else {
            self::assertSame($source['id'], $available[0]['id']);
        }

        if ($action === 'cancel') {
            self::assertSame($target['id'], $available[1]['id']);
            $this->assertDatabaseMissing('slot_reservations', ['appointment_id' => $booking['id']]);
        } else {
            $this->assertDatabaseHas('slot_reservations', [
                'appointment_id' => $booking['id'],
                'doctor_slot_id' => $target['id'],
            ]);
        }

        self::assertSame($otherWindowIds, DoctorSlot::query()->whereKey($otherWindowIds)
            ->whereNull('withdrawn_at')->orderBy('id')->pluck('id')->all());
    }

    /** @return array<string, array{string, bool}> */
    public static function releasesOnAnOverlappingDatedDay(): array
    {
        return [
            'cancel a published slot' => ['cancel', false],
            'reschedule a published slot' => ['reschedule', false],
            'cancel a withdrawn slot' => ['cancel', true],
            'reschedule a withdrawn slot' => ['reschedule', true],
        ];
    }

    #[DataProvider('invalidDaylightSavingTimes')]
    public function test_a_dated_window_rejects_ambiguous_and_missing_local_times(string $date, string $start): void
    {
        $schedule = DoctorWeeklyAvailability::factory()->create(['timezone' => 'America/New_York']);
        $this->withToken($schedule->doctor->createToken('schedule')->plainTextToken);

        $this->putJson("/api/me/availability/dates/{$date}", $this->window(start: $start, end: '04:00'))
            ->assertUnprocessable()->assertJsonValidationErrors('start_time');
        $this->assertDatabaseCount('doctor_availabilities', 0);
        $this->assertDatabaseCount('doctor_slots', 0);
    }

    /** @return array<string, array{string, string}> */
    public static function invalidDaylightSavingTimes(): array
    {
        return [
            'spring gap' => ['2030-03-10', '02:30'],
            'autumn overlap' => ['2030-11-03', '01:30'],
        ];
    }

    public function test_a_doctor_can_save_a_sunday_window_and_retry_without_changing_slot_ids(): void
    {
        $doctor = User::factory()->doctor()->create();
        $otherDoctor = User::factory()->doctor()->create();
        $this->withToken($doctor->createToken('schedule')->plainTextToken);

        $payload = [...$this->window(end: '12:15'), 'date' => '2030-01-07', 'doctor_id' => $otherDoctor->getKey()];
        $first = $this->putJson(self::URL, $payload)
            ->assertOk()
            ->assertJsonPath('data.doctor_id', $doctor->getKey())
            ->assertJsonPath('data.date', self::DATE)
            ->assertJsonPath('data.starts_at', '2030-01-06T10:00:00+00:00')
            ->assertJsonPath('data.ends_at', '2030-01-06T12:15:00+00:00')
            ->assertJsonPath('data.slot_duration_minutes', 60);

        $firstIds = DoctorSlot::query()->orderBy('starts_at')->pluck('id')->all();

        $this->putJson(self::URL, $payload)
            ->assertOk()
            ->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertDatabaseCount('doctor_availabilities', 1);
        self::assertSame(0, $otherDoctor->availabilities()->count());
        self::assertSame($firstIds, DoctorSlot::query()->orderBy('starts_at')->pluck('id')->all());
        self::assertSame(['10:00', '11:00'], $this->publishedTimes());
    }

    public function test_today_publishes_only_complete_slots_starting_after_the_current_time(): void
    {
        $this->travelTo(CarbonImmutable::parse('2030-01-06 10:00:00', 'UTC'));
        $doctor = User::factory()->doctor()->create();

        $this->withToken($doctor->createToken('schedule')->plainTextToken)
            ->putJson(self::URL, $this->window(start: '09:00', end: '12:00'))
            ->assertOk();

        $this->assertDatabaseCount('doctor_slots', 1);
        self::assertSame(['11:00'], $this->publishedTimes());
    }

    public function test_a_duration_change_withdraws_the_old_id_and_issues_a_new_slot_at_the_same_start(): void
    {
        $doctor = User::factory()->doctor()->create();
        $this->withToken($doctor->createToken('schedule')->plainTextToken);
        $this->putJson(self::URL, $this->window(end: '11:00'))->assertOk();
        $original = DoctorSlot::query()->sole();

        $this->putJson(self::URL, $this->window(end: '11:00', duration: 30))->assertOk();

        $replacement = DoctorSlot::query()
            ->whereNull('withdrawn_at')
            ->where('starts_at', $original->starts_at)
            ->sole();

        self::assertNotSame($original->getKey(), $replacement->getKey());
        self::assertNotNull($original->refresh()->withdrawn_at);
        self::assertSame('11:00', $original->ends_at->format('H:i'));
        self::assertSame('10:30', $replacement->ends_at->format('H:i'));
        self::assertSame(['10:00', '10:30'], $this->publishedTimes());
    }

    public function test_an_edit_keeps_the_booking_and_omits_overlapping_replacement_slots(): void
    {
        $doctor = User::factory()->doctor()->create();
        $this->withToken($doctor->createToken('schedule')->plainTextToken);
        $this->putJson(self::URL, $this->window(end: '14:00'))->assertOk();

        $booked = DoctorSlot::query()->where('starts_at', '2030-01-06 11:00:00')->sole();
        $appointment = Appointment::factory()->for($booked, 'slot')->create();
        $reservation = SlotReservation::factory()->for($appointment)->create();

        $this->putJson(self::URL, $this->window(start: '10:30', end: '13:30'))->assertOk();

        self::assertSame(AppointmentStatus::Scheduled, $appointment->refresh()->status);
        self::assertTrue($appointment->slot->is($booked));
        self::assertTrue($appointment->reservation->is($reservation));
        self::assertNotNull($booked->refresh()->withdrawn_at);
        self::assertSame(['12:30'], $this->publishedTimes());
    }

    public function test_guests_and_patients_cannot_save_availability(): void
    {
        $this->putJson(self::URL, $this->window())->assertUnauthorized();

        $patient = User::factory()->create();
        $this->withToken($patient->createToken('schedule')->plainTextToken)
            ->putJson(self::URL, $this->window())
            ->assertForbidden();

        $this->assertDatabaseCount('doctor_availabilities', 0);
    }

    #[DataProvider('invalidWindows')]
    public function test_invalid_windows_leave_the_schedule_unchanged(string $date, array $changes, string $field): void
    {
        $doctor = User::factory()->doctor()->create();
        $this->withToken($doctor->createToken('schedule')->plainTextToken)
            ->putJson('/api/me/availability/dates/'.$date, [...$this->window(), ...$changes])
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('doctor_availabilities', 0);
        $this->assertDatabaseCount('doctor_slots', 0);
    }

    /** @return array<string, array{string, array<string, int|string>, string}> */
    public static function invalidWindows(): array
    {
        return [
            'invalid calendar date' => ['2030-02-30', [], 'date'],
            'past date' => ['2030-01-04', [], 'date'],
            'invalid start' => [self::DATE, ['start_time' => '25:00'], 'start_time'],
            'end before start' => [self::DATE, ['end_time' => '09:00'], 'end_time'],
            'zero duration' => [self::DATE, ['slot_duration_minutes' => 0], 'slot_duration_minutes'],
            'duration does not fit' => [self::DATE, ['slot_duration_minutes' => 181], 'slot_duration_minutes'],
        ];
    }

    public function test_an_ambiguous_existing_schedule_returns_a_conflict_without_changing_data(): void
    {
        config(['app.debug' => false]);
        $doctor = User::factory()->doctor()->create();
        foreach (['09:00', '13:00'] as $time) {
            $startsAt = CarbonImmutable::parse(self::DATE.' '.$time, 'UTC');
            DoctorAvailability::factory()->for($doctor, 'doctor')->create([
                'starts_at' => $startsAt,
                'ends_at' => $startsAt->addHour(),
            ]);
        }

        $detail = 'The existing schedule spans multiple windows or dates.';
        $this->withToken($doctor->createToken('schedule')->plainTextToken)
            ->putJson(self::URL, $this->window())
            ->assertConflict()
            ->assertExactJson([
                'type' => 'about:blank',
                'title' => 'Conflict',
                'status' => 409,
                'detail' => $detail,
                'message' => $detail,
            ]);

        $this->assertDatabaseCount('doctor_availabilities', 2);
        $this->assertDatabaseCount('doctor_slots', 0);
    }

    /** @return array{start_time: string, end_time: string, slot_duration_minutes: int} */
    private function window(string $start = '10:00', string $end = '13:00', int $duration = 60): array
    {
        return ['start_time' => $start, 'end_time' => $end, 'slot_duration_minutes' => $duration];
    }

    /** @return list<string> */
    private function publishedTimes(): array
    {
        return DoctorSlot::query()
            ->whereNull('withdrawn_at')
            ->orderBy('starts_at')
            ->get()
            ->map(static fn (DoctorSlot $slot): string => $slot->starts_at->format('H:i'))
            ->all();
    }
}
