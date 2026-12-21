<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\DoctorAvailability;
use App\Models\DoctorSlot;
use App\Models\SlotReservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AppointmentCancellationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string DATE = '2030-01-06';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse(self::DATE.' 10:59:59', 'UTC'));
    }

    public function test_the_owner_can_cancel_just_before_the_start_and_the_slot_can_be_rebooked(): void
    {
        $owner = User::factory()->create();
        $appointment = $this->newBooking($owner);
        $ownerToken = $owner->createToken('owner')->plainTextToken;

        $this->withToken($ownerToken)
            ->postJson($this->cancelUrl($appointment), ['reason' => 'Schedule changed.'])
            ->assertOk()
            ->assertJsonPath('data.id', $appointment->getKey())
            ->assertJsonPath('data.booking_reference', $appointment->booking_reference)
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancelled_at', '2030-01-06T10:59:59+00:00')
            ->assertJsonPath('data.cancellation_reason', 'Schedule changed.');

        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->getKey(),
            'status' => 'cancelled',
            'cancellation_reason' => 'Schedule changed.',
        ]);
        $this->assertDatabaseCount('slot_reservations', 0);

        $newPatient = User::factory()->create();
        Auth::forgetGuards();
        $this->withToken($newPatient->createToken('booking')->plainTextToken)
            ->getJson($this->slotsUrl($appointment->slot->doctor_id))
            ->assertOk()
            ->assertJsonPath('data.0.id', $appointment->doctor_slot_id);

        $replacementBooking = $this->postJson('/api/appointments', ['doctor_slot_id' => $appointment->doctor_slot_id])
            ->assertCreated();

        Auth::forgetGuards();
        $this->withToken($ownerToken)
            ->postJson($this->cancelUrl($appointment), ['reason' => 'Repeated request.'])
            ->assertConflict();

        $this->assertDatabaseHas('slot_reservations', [
            'appointment_id' => $replacementBooking->json('data.id'),
            'doctor_slot_id' => $appointment->doctor_slot_id,
        ]);
        self::assertSame('Schedule changed.', $appointment->refresh()->cancellation_reason);
    }

    public function test_cancelling_a_withdrawn_booking_keeps_the_slot_unavailable_when_the_schedule_excludes_it(): void
    {
        $owner = User::factory()->create();
        $appointment = $this->newBooking($owner);
        $slot = $appointment->slot;

        $this->saveWindow($slot->doctor, '12:00', '13:00');
        self::assertNotNull($slot->refresh()->withdrawn_at);

        Auth::forgetGuards();
        $this->withToken($owner->createToken('owner')->plainTextToken)
            ->postJson($this->cancelUrl($appointment), ['reason' => 'Unavailable.'])
            ->assertOk();

        $this->assertDatabaseCount('slot_reservations', 0);
        self::assertNotNull($slot->refresh()->withdrawn_at);
        $this->getJson($this->slotsUrl($slot->doctor_id))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.starts_at', '2030-01-06T12:00:00+00:00');
        $this->postJson('/api/appointments', ['doctor_slot_id' => $slot->getKey()])->assertConflict();
    }

    public function test_cancellation_publishes_a_new_id_if_the_schedule_allows_a_previously_withdrawn_time(): void
    {
        $owner = User::factory()->create();
        $appointment = $this->newBooking($owner);
        $oldSlot = $appointment->slot;

        $this->saveWindow($oldSlot->doctor, '12:00', '13:00');
        $this->saveWindow($oldSlot->doctor, '11:00', '13:00');
        self::assertFalse($this->publishedAt($oldSlot)->exists());

        Auth::forgetGuards();
        $this->withToken($owner->createToken('owner')->plainTextToken)
            ->postJson($this->cancelUrl($appointment), ['reason' => 'Schedule changed.'])
            ->assertOk();

        $newSlot = $this->publishedAt($oldSlot)->sole();
        self::assertNotSame($oldSlot->getKey(), $newSlot->getKey());
        self::assertNotNull($oldSlot->refresh()->withdrawn_at);
        self::assertSame($oldSlot->getKey(), $appointment->refresh()->doctor_slot_id);
        $this->getJson($this->slotsUrl($oldSlot->doctor_id))
            ->assertOk()
            ->assertJsonPath('data.0.id', $newSlot->getKey());
    }

    public function test_guests_other_patients_and_unrelated_doctors_cannot_cancel_a_booking(): void
    {
        $owner = User::factory()->create();
        $otherPatient = User::factory()->create();
        $appointment = $this->newBooking($owner);
        $payload = ['reason' => 'Requested by someone else.'];

        $this->postJson($this->cancelUrl($appointment), $payload)->assertUnauthorized();
        $this->withToken($otherPatient->createToken('other')->plainTextToken)
            ->postJson($this->cancelUrl($appointment), $payload)
            ->assertForbidden();

        Auth::forgetGuards();
        $this->withToken(User::factory()->doctor()->create()->createToken('doctor')->plainTextToken)
            ->postJson($this->cancelUrl($appointment), $payload)
            ->assertForbidden();

        $this->assertBookingIntact($appointment);
    }

    public function test_the_treating_doctor_can_cancel_before_start_and_the_reservation_is_released(): void
    {
        $appointment = $this->newBooking(User::factory()->create());
        $this->withToken($appointment->slot->doctor->createToken('doctor')->plainTextToken)
            ->postJson($this->cancelUrl($appointment), ['reason' => 'Doctor unavailable.'])
            ->assertOk()->assertJsonPath('data.cancellation_reason', 'Doctor unavailable.');

        $this->assertDatabaseMissing('slot_reservations', ['appointment_id' => $appointment->id]);
        $this->assertDatabaseHas('notifications', ['type' => 'appointment-cancelled', 'notifiable_id' => $appointment->patient_id]);
    }

    #[DataProvider('startOffsets')]
    public function test_an_appointment_cannot_be_cancelled_at_or_after_its_start(int $elapsedSeconds): void
    {
        $owner = User::factory()->create();
        $appointment = $this->newBooking($owner);
        $this->travelTo($appointment->slot->starts_at->addSeconds($elapsedSeconds));

        $this->withToken($owner->createToken('owner')->plainTextToken)
            ->postJson($this->cancelUrl($appointment), ['reason' => 'Too late.'])
            ->assertConflict();

        $this->assertBookingIntact($appointment);
    }

    /** @return array<string, array{int}> */
    public static function startOffsets(): array
    {
        return ['exact start' => [0], 'after start' => [1]];
    }

    #[DataProvider('invalidReasons')]
    public function test_invalid_reasons_leave_the_booking_intact(array $payload): void
    {
        $owner = User::factory()->create();
        $appointment = $this->newBooking($owner);

        $this->withToken($owner->createToken('owner')->plainTextToken)
            ->postJson($this->cancelUrl($appointment), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->assertBookingIntact($appointment);
    }

    /** @return array<string, array{array<string, string|list<string>>}> */
    public static function invalidReasons(): array
    {
        return [
            'missing' => [[]],
            'blank' => [['reason' => '   ']],
            'wrong type' => [['reason' => ['Invalid']]],
            'too long' => [['reason' => str_repeat('a', 501)]],
        ];
    }

    public function test_a_slot_republication_failure_rolls_back_cancellation_and_the_reservation_release(): void
    {
        $owner = User::factory()->create();
        $appointment = $this->newBooking($owner);
        $slot = $appointment->slot;
        $this->saveWindow($slot->doctor, '12:00', '13:00');
        $this->saveWindow($slot->doctor, '11:00', '13:00');

        $attempted = false;
        DB::listen(static function (QueryExecuted $query) use (&$attempted): void {
            if (preg_match('/^insert into [\x60"]doctor_slots[\x60"]/i', $query->sql) === 1) {
                $attempted = true;
                throw new RuntimeException('Simulated failure after publishing the replacement slot.');
            }
        });

        Auth::forgetGuards();
        $this->withToken($owner->createToken('owner')->plainTextToken)
            ->postJson($this->cancelUrl($appointment), ['reason' => 'Schedule changed.'])
            ->assertServerError();

        self::assertTrue($attempted);
        $this->assertBookingIntact($appointment);
        self::assertFalse($this->publishedAt($slot)->exists());
    }

    private function newBooking(User $owner): Appointment
    {
        $start = CarbonImmutable::parse(self::DATE.' 11:00:00', 'UTC');
        $availability = DoctorAvailability::factory()->create([
            'starts_at' => $start,
            'ends_at' => $start->addHour(),
            'slot_duration_minutes' => 60,
        ]);
        $slot = DoctorSlot::factory()->for($availability, 'availability')->create();
        $appointment = Appointment::factory()->for($slot, 'slot')->for($owner, 'patient')->create();
        SlotReservation::factory()->for($appointment)->create();

        return $appointment->setRelation('slot', $slot);
    }

    private function saveWindow(User $doctor, string $start, string $end): void
    {
        Auth::forgetGuards();

        $this->withToken($doctor->createToken('schedule')->plainTextToken)
            ->putJson('/api/me/availability/dates/'.self::DATE, [
                'start_time' => $start,
                'end_time' => $end,
                'slot_duration_minutes' => 60,
            ])
            ->assertOk();
    }

    private function assertBookingIntact(Appointment $appointment): void
    {
        self::assertSame(AppointmentStatus::Scheduled, $appointment->refresh()->status);
        self::assertNull($appointment->cancelled_at);
        self::assertNull($appointment->cancellation_reason);

        $this->assertDatabaseHas('slot_reservations', [
            'appointment_id' => $appointment->getKey(),
            'doctor_slot_id' => $appointment->doctor_slot_id,
        ]);
    }

    private function slotsUrl(int $doctorId): string
    {
        return '/api/doctors/'.$doctorId.'/slots?date='.self::DATE;
    }

    private function cancelUrl(Appointment $appointment): string
    {
        return '/api/appointments/'.$appointment->getKey().'/cancel';
    }

    /** @return \Illuminate\Database\Eloquent\Builder<DoctorSlot> */
    private function publishedAt(DoctorSlot $slot): \Illuminate\Database\Eloquent\Builder
    {
        return DoctorSlot::query()
            ->where('doctor_id', $slot->doctor_id)
            ->where('published_starts_at', $slot->starts_at);
    }
}
