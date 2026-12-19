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

class AppointmentReschedulingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string DATE = '2030-01-06';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse(self::DATE.' 09:59:59', 'UTC'));
    }

    #[DataProvider('targetDates')]
    public function test_an_owner_can_move_a_future_booking_without_changing_its_reference_or_reservation_id(
        string $targetDate,
    ): void {
        $appointment = $this->newBooking();
        $source = $appointment->slot;
        $reservation = $appointment->reservation;
        $window = $targetDate === self::DATE
            ? $source->availability
            : DoctorAvailability::factory()->for($source->doctor, 'doctor')->create([
                'starts_at' => CarbonImmutable::parse($targetDate.' 10:00', 'UTC'),
                'ends_at' => CarbonImmutable::parse($targetDate.' 12:00', 'UTC'),
                'slot_duration_minutes' => 60,
            ]);
        $target = $this->slot($window, $targetDate.' 11:00');
        $this->authenticate($appointment->patient);

        $this->postJson($this->url($appointment), ['target_slot_id' => $target->getKey()])
            ->assertOk()
            ->assertJsonPath('data.id', $appointment->getKey())
            ->assertJsonPath('data.booking_reference', $appointment->booking_reference)
            ->assertJsonPath('data.doctor_id', $source->doctor_id)
            ->assertJsonPath('data.doctor_slot_id', $target->getKey())
            ->assertJsonPath('data.starts_at', $targetDate.'T11:00:00+00:00')
            ->assertJsonPath('data.status', 'scheduled');

        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('slot_reservations', 1);
        $this->assertDatabaseHas('slot_reservations', [
            'id' => $reservation->getKey(),
            'appointment_id' => $appointment->getKey(),
            'doctor_slot_id' => $target->getKey(),
        ]);
        self::assertNull($target->refresh()->withdrawn_at);
        self::assertFalse($source->reservation()->exists());
        $this->getJson('/api/doctors/'.$source->doctor_id.'/slots?date='.self::DATE)
            ->assertOk()
            ->assertJsonPath('data.0.id', $source->getKey());
    }

    /** @return array<string, array{string}> */
    public static function targetDates(): array
    {
        return ['same day' => [self::DATE], 'different day' => ['2030-01-07']];
    }

    public function test_a_move_does_not_republish_an_old_slot_excluded_by_the_current_schedule(): void
    {
        $appointment = $this->newBooking();
        $source = $appointment->slot;
        $this->authenticate($source->doctor);

        $this->putJson('/api/me/availability/dates/'.self::DATE, [
            'start_time' => '11:00',
            'end_time' => '12:00',
            'slot_duration_minutes' => 60,
        ])->assertOk();

        $target = DoctorSlot::query()->whereNull('withdrawn_at')->sole();
        self::assertNotNull($source->refresh()->withdrawn_at);
        $this->authenticate($appointment->patient);

        $this->postJson($this->url($appointment), ['target_slot_id' => $target->getKey()])
            ->assertOk()
            ->assertJsonPath('data.doctor_slot_id', $target->getKey());

        self::assertNotNull($source->refresh()->withdrawn_at);
        self::assertFalse($source->reservation()->exists());
        $this->getJson('/api/doctors/'.$source->doctor_id.'/slots?date='.self::DATE)
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_unauthenticated_users_another_patient_and_the_doctor_cannot_reschedule(): void
    {
        $appointment = $this->newBooking();
        $target = $this->slot($appointment->slot->availability, self::DATE.' 11:00');
        $payload = ['target_slot_id' => $target->getKey()];
        $originalSlotId = $appointment->doctor_slot_id;
        $reservationId = $appointment->reservation->getKey();

        $this->postJson($this->url($appointment), $payload)->assertUnauthorized();
        $this->authenticate(User::factory()->create());
        $this->postJson($this->url($appointment), $payload)->assertForbidden();
        $this->authenticate($appointment->slot->doctor);
        $this->postJson($this->url($appointment), $payload)->assertForbidden();

        $this->assertOriginalBooking($appointment, $originalSlotId, $reservationId);
        self::assertFalse($target->reservation()->exists());
    }

    public function test_the_current_slot_and_a_slot_from_another_doctor_are_invalid_targets(): void
    {
        $appointment = $this->newBooking();
        $differentDoctorSlot = DoctorSlot::factory()->create();
        $originalSlotId = $appointment->doctor_slot_id;
        $reservationId = $appointment->reservation->getKey();
        $this->authenticate($appointment->patient);

        foreach ([$originalSlotId, $differentDoctorSlot->getKey()] as $slotId) {
            $this->postJson($this->url($appointment), ['target_slot_id' => $slotId])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('target_slot_id');
        }

        $this->assertOriginalBooking($appointment, $originalSlotId, $reservationId);
        self::assertFalse($differentDoctorSlot->reservation()->exists());
    }

    public function test_a_reserved_target_leaves_both_appointments_and_reservations_intact(): void
    {
        $appointment = $this->newBooking();
        $target = $this->slot($appointment->slot->availability, self::DATE.' 11:00');
        $other = Appointment::factory()->for($target, 'slot')->create();
        $otherReservation = SlotReservation::factory()->for($other)->create();
        $originalSlotId = $appointment->doctor_slot_id;
        $reservationId = $appointment->reservation->getKey();
        $this->authenticate($appointment->patient);

        $this->postJson($this->url($appointment), ['target_slot_id' => $target->getKey()])->assertConflict();

        $this->assertOriginalBooking($appointment, $originalSlotId, $reservationId);
        $this->assertOriginalBooking($other, $target->getKey(), $otherReservation->getKey());
        $this->assertDatabaseCount('appointments', 2);
        $this->assertDatabaseCount('slot_reservations', 2);
    }

    #[DataProvider('unavailableTargetTimes')]
    public function test_a_withdrawn_or_started_target_leaves_the_original_reservation_intact(string $time, bool $withdrawn): void
    {
        $appointment = $this->newBooking();
        $target = $this->slot($appointment->slot->availability, self::DATE.' '.$time);
        if ($withdrawn) {
            $target->withdrawn_at = now();
            $target->save();
        }
        $originalSlotId = $appointment->doctor_slot_id;
        $reservationId = $appointment->reservation->getKey();
        $this->authenticate($appointment->patient);

        $this->postJson($this->url($appointment), ['target_slot_id' => $target->getKey()])->assertConflict();

        $this->assertOriginalBooking($appointment, $originalSlotId, $reservationId);
        self::assertFalse($target->reservation()->exists());
    }

    /** @return array<string, array{string, bool}> */
    public static function unavailableTargetTimes(): array
    {
        return [
            'withdrawn' => ['11:00', true],
            'exact target start' => ['09:59:59', false],
            'past target' => ['09:00', false],
        ];
    }

    #[DataProvider('sourceStartOffsets')]
    public function test_an_appointment_cannot_be_moved_at_or_after_its_start(int $seconds): void
    {
        $appointment = $this->newBooking();
        $target = $this->slot($appointment->slot->availability, self::DATE.' 11:00');
        $originalSlotId = $appointment->doctor_slot_id;
        $reservationId = $appointment->reservation->getKey();
        $this->travelTo($appointment->slot->starts_at->addSeconds($seconds));
        $this->authenticate($appointment->patient);

        $this->postJson($this->url($appointment), ['target_slot_id' => $target->getKey()])->assertConflict();

        $this->assertOriginalBooking($appointment, $originalSlotId, $reservationId);
        self::assertFalse($target->reservation()->exists());
    }

    /** @return array<string, array{int}> */
    public static function sourceStartOffsets(): array
    {
        return ['exact start' => [0], 'after start' => [1]];
    }

    public function test_a_cancelled_appointment_cannot_be_rescheduled(): void
    {
        $appointment = $this->newBooking();
        $target = $this->slot($appointment->slot->availability, self::DATE.' 11:00');
        $originalSlotId = $appointment->doctor_slot_id;
        $this->authenticate($appointment->patient);

        $this->postJson('/api/appointments/'.$appointment->getKey().'/cancel', ['reason' => 'Plans changed.'])
            ->assertOk();
        $this->postJson($this->url($appointment), ['target_slot_id' => $target->getKey()])
            ->assertConflict();

        self::assertSame(AppointmentStatus::Cancelled, $appointment->refresh()->status);
        self::assertSame($originalSlotId, $appointment->doctor_slot_id);
        self::assertSame('Plans changed.', $appointment->cancellation_reason);
        $this->assertDatabaseCount('slot_reservations', 0);
    }

    public function test_an_unknown_target_id_leaves_the_original_booking_intact(): void
    {
        $appointment = $this->newBooking();
        $originalSlotId = $appointment->doctor_slot_id;
        $reservationId = $appointment->reservation->getKey();
        $this->authenticate($appointment->patient);

        $this->postJson($this->url($appointment), ['target_slot_id' => PHP_INT_MAX])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('target_slot_id');

        $this->assertOriginalBooking($appointment, $originalSlotId, $reservationId);
    }

    public function test_a_failure_after_the_reservation_cascades_rolls_back_the_move(): void
    {
        $appointment = $this->newBooking();
        $target = $this->slot($appointment->slot->availability, self::DATE.' 11:00');
        $originalSlotId = $appointment->doctor_slot_id;
        $reservationId = $appointment->reservation->getKey();
        $targetSlotId = $target->getKey();
        $reservationMoved = false;

        DB::listen(static function (QueryExecuted $query) use ($reservationId, $targetSlotId, &$reservationMoved): void {
            if (preg_match('/^update [\x60"]appointments[\x60"] set/i', $query->sql) !== 1) {
                return;
            }

            $reservationMoved = DB::table('slot_reservations')
                ->where('id', $reservationId)
                ->where('doctor_slot_id', $targetSlotId)
                ->exists();

            throw new RuntimeException('Simulated failure after the appointment and reservation moved.');
        });

        $this->authenticate($appointment->patient);
        $this->postJson($this->url($appointment), ['target_slot_id' => $targetSlotId])->assertServerError();

        self::assertTrue($reservationMoved);
        $this->assertOriginalBooking($appointment, $originalSlotId, $reservationId);
        self::assertFalse($target->reservation()->exists());
    }

    private function newBooking(): Appointment
    {
        $window = DoctorAvailability::factory()->create([
            'starts_at' => CarbonImmutable::parse(self::DATE.' 09:00', 'UTC'),
            'ends_at' => CarbonImmutable::parse(self::DATE.' 12:00', 'UTC'),
            'slot_duration_minutes' => 60,
        ]);
        $slot = $this->slot($window, self::DATE.' 10:00');
        $appointment = Appointment::factory()->for($slot, 'slot')->create();
        SlotReservation::factory()->for($appointment)->create();

        return $appointment->setRelation('slot', $slot);
    }

    private function slot(DoctorAvailability $window, string $time): DoctorSlot
    {
        return DoctorSlot::factory()->for($window, 'availability')->create([
            'starts_at' => CarbonImmutable::parse($time, 'UTC'),
        ]);
    }

    private function authenticate(User $user): void
    {
        Auth::forgetGuards();
        $this->withToken($user->createToken('reschedule')->plainTextToken);
    }

    private function url(Appointment $appointment): string
    {
        return '/api/appointments/'.$appointment->getKey().'/reschedule';
    }

    private function assertOriginalBooking(Appointment $appointment, int $slotId, int $reservationId): void
    {
        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->getKey(),
            'doctor_slot_id' => $slotId,
            'status' => AppointmentStatus::Scheduled->value,
        ]);
        $this->assertDatabaseHas('slot_reservations', [
            'id' => $reservationId,
            'appointment_id' => $appointment->getKey(),
            'doctor_slot_id' => $slotId,
        ]);
    }
}
