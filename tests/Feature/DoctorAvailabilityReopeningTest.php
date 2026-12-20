<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\DoctorAvailabilityClosure;
use App\Models\DoctorSlot;
use App\Models\DoctorWeeklyAvailability;
use App\Models\SlotReservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\TestCase;

class DoctorAvailabilityReopeningTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string SUNDAY = '2030-01-06';
    private const string CLOSURES_URL = '/api/me/availability/closures';
    private const string CLOSURE_URL = self::CLOSURES_URL.'/'.self::SUNDAY;
    private const string DATED_URL = '/api/me/availability/dates/'.self::SUNDAY;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2030-01-05 12:00:00', 'UTC'));
    }

    public function test_a_doctor_lists_only_their_own_closures_in_date_order(): void
    {
        $doctor = User::factory()->doctor()->create();
        $otherClosure = DoctorAvailabilityClosure::factory()->create();
        $this->authenticate($doctor);

        $this->getJson(self::CLOSURES_URL)->assertOk()->assertJsonCount(0, 'data');
        $this->putJson(self::CLOSURES_URL.'/2030-01-09')->assertCreated();
        $this->putJson(self::CLOSURE_URL)->assertCreated();

        $this->getJson(self::CLOSURES_URL.'?doctor_id='.$otherClosure->doctor_id)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.doctor_id', $doctor->id)
            ->assertJsonPath('data.0.date', self::SUNDAY)
            ->assertJsonPath('data.0.starts_at', '2030-01-06T00:00:00+00:00')
            ->assertJsonPath('data.1.doctor_id', $doctor->id)
            ->assertJsonPath('data.1.date', '2030-01-09');
    }

    public function test_guests_and_patients_cannot_list_or_reopen_closures(): void
    {
        $this->getJson(self::CLOSURES_URL)->assertUnauthorized();
        $this->deleteJson(self::CLOSURE_URL)->assertUnauthorized();

        $this->authenticate(User::factory()->create());
        $this->getJson(self::CLOSURES_URL)->assertForbidden();
        $this->deleteJson(self::CLOSURE_URL)->assertForbidden();
    }

    public function test_reopening_rejects_an_invalid_date_and_cannot_remove_another_doctors_closure(): void
    {
        $otherClosure = DoctorAvailabilityClosure::factory()->create();
        $this->authenticate(User::factory()->doctor()->create());

        $this->deleteJson(self::CLOSURES_URL.'/2030-02-30')->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->deleteJson(self::CLOSURE_URL, ['doctor_id' => $otherClosure->doctor_id])->assertNotFound();

        $this->assertModelExists($otherClosure);
        $this->assertDatabaseCount('doctor_slots', 0);
    }

    public function test_reopening_manual_availability_uses_a_fresh_slot_id_and_keeps_the_existing_booking(): void
    {
        $doctor = User::factory()->doctor()->create();
        $this->authenticate($doctor);
        $this->saveManualWindow();
        [$booked, $unbooked] = $this->publishedSlots($doctor)->all();
        $appointment = Appointment::factory()->for($booked, 'slot')->create();
        $reservation = SlotReservation::factory()->for($appointment)->create();

        $this->putJson(self::CLOSURE_URL)->assertCreated();
        $this->deleteJson(self::CLOSURE_URL)->assertNoContent();
        $this->deleteJson(self::CLOSURE_URL)->assertNotFound();
        $this->getJson(self::CLOSURES_URL)->assertOk()->assertJsonCount(0, 'data');

        $replacement = $this->publishedSlots($doctor)->sole();
        self::assertNotSame($unbooked->id, $replacement->id);
        self::assertTrue($replacement->starts_at->eq($unbooked->starts_at));
        self::assertTrue($replacement->ends_at->eq($unbooked->ends_at));
        self::assertNotNull($unbooked->refresh()->withdrawn_at);
        self::assertNotNull($booked->refresh()->withdrawn_at);
        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'doctor_slot_id' => $booked->id,
            'booking_reference' => $appointment->booking_reference,
            'status' => AppointmentStatus::Scheduled->value,
        ]);
        $this->assertDatabaseHas('slot_reservations', [
            'id' => $reservation->id,
            'appointment_id' => $appointment->id,
            'doctor_slot_id' => $booked->id,
        ]);

        $this->authenticate(User::factory()->create());
        $this->postJson('/api/appointments', ['doctor_slot_id' => $unbooked->id])->assertConflict();
        $this->postJson('/api/appointments', ['doctor_slot_id' => $replacement->id])->assertCreated()
            ->assertJsonPath('data.doctor_slot_id', $replacement->id);
    }

    public function test_reopening_publishes_current_sunday_hours_across_utc_midnight_and_skips_breaks(): void
    {
        $windows = ['sunday' => [['start_time' => '05:00', 'end_time' => '08:00']]];
        $schedule = DoctorWeeklyAvailability::factory()->create(['days' => $windows]);
        $doctor = $schedule->doctor;
        $this->generateSundaySlots($doctor);
        $oldSlots = $this->publishedSlots($doctor);
        self::assertCount(3, $oldSlots);

        $this->authenticate($doctor);
        $this->putJson(self::CLOSURE_URL)->assertCreated();
        $windows['sunday'][0]['breaks'] = [['start_time' => '07:00', 'end_time' => '08:00']];
        $this->putJson('/api/me/availability', ['timezone' => 'Asia/Kolkata', 'days' => $windows])->assertOk();
        $this->deleteJson(self::CLOSURE_URL)->assertNoContent();

        $replacementSlots = $this->publishedSlots($doctor);
        self::assertSame(['2030-01-05 23:30:00', '2030-01-06 00:30:00'], $this->slotStarts($replacementSlots));
        self::assertSame([], array_intersect($oldSlots->modelKeys(), $replacementSlots->modelKeys()));
        $this->generateSundaySlots($doctor);
        self::assertSame($replacementSlots->modelKeys(), $this->publishedSlots($doctor)->modelKeys());
    }

    public function test_reopening_uses_the_saved_boundaries_and_respects_an_overlapping_closure(): void
    {
        $schedule = DoctorWeeklyAvailability::factory()->create();
        $doctor = $schedule->doctor;
        $this->authenticate($doctor);
        $this->putJson(self::CLOSURE_URL)->assertCreated();
        $this->putJson('/api/me/availability', [
            'timezone' => 'UTC',
            'days' => [
                'saturday' => [['start_time' => '22:00', 'end_time' => '23:00']],
                'sunday' => [
                    ['start_time' => '10:00', 'end_time' => '11:00'],
                    ['start_time' => '20:00', 'end_time' => '21:00'],
                ],
            ],
        ])->assertOk();
        $this->putJson(self::CLOSURES_URL.'/2030-01-05')->assertCreated();
        $this->generateSundaySlots($doctor);
        $unaffected = $this->publishedSlots($doctor)->sole();
        self::assertSame('2030-01-06 20:00:00', $unaffected->starts_at->toDateTimeString());

        $this->deleteJson(self::CLOSURE_URL)->assertNoContent();

        $this->getJson(self::CLOSURES_URL)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.date', '2030-01-05');
        $published = $this->publishedSlots($doctor);
        self::assertSame(['2030-01-06 10:00:00', '2030-01-06 20:00:00'], $this->slotStarts($published));
        self::assertSame($unaffected->id, $published->last()->id);
    }

    public function test_reopening_a_valid_closure_can_publish_on_the_last_representable_utc_date(): void
    {
        $date = '9999-12-30';
        $weekday = strtolower(CarbonImmutable::parse($date, 'UTC')->format('l'));
        $schedule = DoctorWeeklyAvailability::factory()->create([
            'timezone' => 'America/New_York',
            'days' => [$weekday => [['start_time' => '20:00', 'end_time' => '21:00']]],
        ]);
        $this->authenticate($schedule->doctor);
        $path = self::CLOSURES_URL.'/'.$date;

        $this->putJson($path)->assertCreated();
        $this->deleteJson($path)->assertNoContent();

        self::assertSame(['9999-12-31 01:00:00'], $this->slotStarts($this->publishedSlots($schedule->doctor)));
    }

    public function test_reopening_after_a_timezone_change_republishes_the_last_supported_local_date(): void
    {
        $closedDate = '9999-12-30';
        $schedule = DoctorWeeklyAvailability::factory()->create([
            'timezone' => 'Pacific/Pago_Pago',
            'days' => ['thursday' => [['start_time' => '07:00', 'end_time' => '08:00']]],
        ]);
        $doctor = $schedule->doctor;
        $this->artisan('availability:generate-weekly-slots', [
            'doctor_id' => $doctor->id,
            'date' => $closedDate,
        ])->assertSuccessful();
        $originalSlot = $this->publishedSlots($doctor)->sole();

        $this->authenticate($doctor);
        $path = self::CLOSURES_URL.'/'.$closedDate;
        $this->putJson($path)->assertCreated()
            ->assertJsonPath('data.starts_at', '9999-12-30T11:00:00+00:00')
            ->assertJsonPath('data.ends_at', '9999-12-31T11:00:00+00:00');
        $this->putJson('/api/me/availability', [
            'timezone' => 'Pacific/Kiritimati',
            'days' => [
                'friday' => [['start_time' => '08:00', 'end_time' => '09:00']],
                'saturday' => [['start_time' => '00:00', 'end_time' => '01:00']],
            ],
        ])->assertOk();

        $this->deleteJson($path)->assertNoContent();

        $replacement = $this->publishedSlots($doctor)->sole();
        self::assertNotSame($originalSlot->id, $replacement->id);
        self::assertNotNull($originalSlot->refresh()->withdrawn_at);
        self::assertSame('9999-12-30 18:00:00', $replacement->starts_at->toDateTimeString());
        self::assertTrue($replacement->starts_at->eq($originalSlot->starts_at));
        self::assertTrue($replacement->ends_at->eq($originalSlot->ends_at));
        $this->assertDatabaseHas('doctor_availabilities', [
            'id' => $replacement->doctor_availability_id,
            'weekly_date' => '9999-12-31',
        ]);
        $this->assertDatabaseCount('doctor_availability_closures', 0);
    }

    public function test_removing_a_past_closure_does_not_republish_expired_slots(): void
    {
        $doctor = User::factory()->doctor()->create();
        $this->authenticate($doctor);
        $this->saveManualWindow();
        $this->putJson(self::CLOSURE_URL)->assertCreated();

        $this->travelTo(CarbonImmutable::parse('2030-01-08 12:00:00', 'UTC'));
        $this->deleteJson(self::CLOSURE_URL)->assertNoContent();

        $this->assertDatabaseCount('doctor_availability_closures', 0);
        $this->assertDatabaseCount('doctor_slots', 2);
        self::assertTrue($this->publishedSlots($doctor)->isEmpty());
    }

    public function test_a_slot_insert_failure_rolls_back_closure_removal_and_publication(): void
    {
        $doctor = User::factory()->doctor()->create();
        $this->authenticate($doctor);
        $this->saveManualWindow();
        $closure = $this->putJson(self::CLOSURE_URL)->assertCreated();

        Exceptions::fake();
        DB::listen(static function (QueryExecuted $query): void {
            if (str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'doctor_slots')) {
                throw new RuntimeException('Slot publication failed.');
            }
        });

        $this->deleteJson(self::CLOSURE_URL)->assertInternalServerError();

        Exceptions::assertReported(RuntimeException::class);
        $this->assertDatabaseHas('doctor_availability_closures', ['id' => $closure->json('data.id')]);
        $this->assertDatabaseCount('doctor_slots', 2);
        self::assertTrue($this->publishedSlots($doctor)->isEmpty());
    }

    private function saveManualWindow(): void
    {
        $this->putJson(self::DATED_URL, [
            'start_time' => '10:00',
            'end_time' => '12:00',
            'slot_duration_minutes' => 60,
        ])->assertOk();
    }

    private function generateSundaySlots(User $doctor): void
    {
        $this->artisan('availability:generate-weekly-slots', [
            'doctor_id' => $doctor->id,
            'date' => self::SUNDAY,
        ])->assertSuccessful();
    }

    private function authenticate(User $user): void
    {
        Auth::forgetGuards();
        $this->withToken($user->createToken('availability-closure')->plainTextToken);
    }

    /** @return Collection<int, DoctorSlot> */
    private function publishedSlots(User $doctor): Collection
    {
        return DoctorSlot::query()->where('doctor_id', $doctor->id)->whereNull('withdrawn_at')->orderBy('starts_at')->get();
    }

    /**
     * @param Collection<int, DoctorSlot> $slots
     * @return list<string>
     */
    private function slotStarts(Collection $slots): array
    {
        return $slots->map(static fn (DoctorSlot $slot): string => $slot->starts_at->toDateTimeString())->all();
    }
}
