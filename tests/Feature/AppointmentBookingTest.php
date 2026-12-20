<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DoctorAvailability;
use App\Models\DoctorSlot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AppointmentBookingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string URL = '/api/appointments';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2030-01-06 09:00:00', 'UTC'));
    }

    public function test_a_patient_can_book_a_slot_and_receive_the_booking_reference(): void
    {
        $patient = User::factory()->create();
        $otherPatient = User::factory()->create();
        $slot = $this->slotStartingAt(CarbonImmutable::now('UTC')->addHour());

        $booking = $this->withToken($patient->createToken('booking')->plainTextToken)
            ->postJson(self::URL, [
                'doctor_slot_id' => $slot->getKey(),
                'patient_id' => $otherPatient->getKey(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.doctor_id', $slot->doctor_id)
            ->assertJsonPath('data.doctor_slot_id', $slot->getKey())
            ->assertJsonPath('data.starts_at', '2030-01-06T10:00:00+00:00')
            ->assertJsonPath('data.ends_at', '2030-01-06T11:00:00+00:00')
            ->assertJsonPath('data.booked_for', 'self')
            ->assertJsonPath('data.attendee', null)
            ->assertJsonPath('data.status', 'scheduled');

        self::assertTrue(Str::isUlid($booking->json('data.booking_reference')));
        $this->assertDatabaseHas('appointments', [
            'id' => $booking->json('data.id'),
            'patient_id' => $patient->getKey(),
            'doctor_slot_id' => $slot->getKey(),
            'booking_reference' => $booking->json('data.booking_reference'),
            'booked_for' => 'self',
            'attendee_name' => null,
            'attendee_relationship' => null,
        ]);
        $this->assertDatabaseHas('slot_reservations', [
            'appointment_id' => $booking->json('data.id'),
            'doctor_slot_id' => $slot->getKey(),
        ]);
        $this->getJson('/api/doctors/'.$slot->doctor_id.'/slots')->assertJsonPath('data', []);
    }

    public function test_a_withdrawn_slot_id_is_rejected_after_a_schedule_edit_even_with_a_replacement(): void
    {
        config(['app.debug' => false]);
        $doctor = User::factory()->doctor()->create();
        $patient = User::factory()->create();
        $schedule = '/api/me/availability/dates/2030-01-06';
        $window = ['start_time' => '10:00', 'end_time' => '11:00', 'slot_duration_minutes' => 60];

        $this->withToken($doctor->createToken('schedule')->plainTextToken)
            ->putJson($schedule, $window)->assertOk();
        $original = DoctorSlot::query()->sole();

        $this->putJson($schedule, [...$window, 'slot_duration_minutes' => 30])->assertOk();

        $replacement = DoctorSlot::query()
            ->whereNull('withdrawn_at')
            ->where('starts_at', $original->starts_at)
            ->sole();
        self::assertNotNull($original->refresh()->withdrawn_at);
        self::assertNotSame($original->getKey(), $replacement->getKey());

        Auth::forgetGuards();

        $this->withToken($patient->createToken('booking')->plainTextToken)
            ->postJson(self::URL, ['doctor_slot_id' => $original->getKey()])
            ->assertConflict()
            ->assertExactJson([
                'message' => 'This slot is no longer available. Refresh the available slots and try again.',
            ]);

        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('slot_reservations', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_a_second_booking_for_an_occupied_slot_leaves_the_original_reservation_intact(): void
    {
        $firstPatient = User::factory()->create();
        $secondPatient = User::factory()->create();
        $slot = $this->slotStartingAt(CarbonImmutable::now('UTC')->addHour());
        $payload = ['doctor_slot_id' => $slot->getKey()];

        $winner = $this->withToken($firstPatient->createToken('booking')->plainTextToken)
            ->postJson(self::URL, $payload)->assertCreated();

        Auth::forgetGuards();

        $this->withToken($secondPatient->createToken('booking')->plainTextToken)
            ->postJson(self::URL, $payload)->assertConflict();

        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('slot_reservations', 1);
        $this->assertDatabaseHas('slot_reservations', [
            'appointment_id' => $winner->json('data.id'),
            'doctor_slot_id' => $slot->getKey(),
        ]);
    }

    #[DataProvider('closedSlotOffsets')]
    public function test_a_slot_cannot_be_booked_at_or_after_its_start(int $offsetMinutes): void
    {
        $patient = User::factory()->create();
        $slot = $this->slotStartingAt(CarbonImmutable::now('UTC')->addMinutes($offsetMinutes));

        $this->withToken($patient->createToken('booking')->plainTextToken)
            ->postJson(self::URL, ['doctor_slot_id' => $slot->getKey()])
            ->assertConflict();

        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('slot_reservations', 0);
    }

    /** @return array<string, array{int}> */
    public static function closedSlotOffsets(): array
    {
        return ['exact start' => [0], 'past start' => [-1]];
    }

    /** @param array<string, int|string> $payload */
    #[DataProvider('invalidSlotIds')]
    public function test_a_missing_invalid_or_unknown_slot_id_is_rejected(array $payload): void
    {
        $patient = User::factory()->create();

        $this->withToken($patient->createToken('booking')->plainTextToken)
            ->postJson(self::URL, $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('doctor_slot_id');

        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('slot_reservations', 0);
    }

    /** @return array<string, array{array<string, int|string>}> */
    public static function invalidSlotIds(): array
    {
        return [
            'missing' => [[]],
            'not an integer' => [['doctor_slot_id' => 'invalid']],
            'not a positive ID' => [['doctor_slot_id' => 0]],
            'unknown ID' => [['doctor_slot_id' => PHP_INT_MAX]],
        ];
    }

    public function test_guests_and_doctors_cannot_book_slots(): void
    {
        $slot = $this->slotStartingAt(CarbonImmutable::now('UTC')->addHour());
        $payload = ['doctor_slot_id' => $slot->getKey()];

        $this->postJson(self::URL, $payload)->assertUnauthorized();
        $this->withToken($slot->doctor->createToken('booking')->plainTextToken)
            ->postJson(self::URL, $payload)
            ->assertForbidden();

        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('slot_reservations', 0);
    }

    private function slotStartingAt(CarbonImmutable $startsAt): DoctorSlot
    {
        $window = DoctorAvailability::factory()->create([
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHour(),
            'slot_duration_minutes' => 60,
        ]);

        return DoctorSlot::factory()->for($window, 'availability')->create();
    }
}
