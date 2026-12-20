<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AttendeeRelationship;
use App\Models\DoctorSlot;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AppointmentAttendeeBookingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string URL = '/api/appointments';

    public function test_a_patient_can_explicitly_book_for_themselves(): void
    {
        $patient = User::factory()->create();
        $slot = DoctorSlot::factory()->create();

        $this->authenticate($patient);
        $booking = $this->postJson(self::URL, [
            'doctor_slot_id' => $slot->id,
            'booked_for' => 'self',
        ])->assertCreated()
            ->assertJsonPath('data.booked_for', 'self')
            ->assertJsonPath('data.attendee', null);

        $this->assertDatabaseHas('appointments', [
            'id' => $booking->json('data.id'),
            'patient_id' => $patient->id,
            'booked_for' => 'self',
            'attendee_name' => null,
            'attendee_relationship' => null,
        ]);
    }

    #[DataProvider('attendeeRelationships')]
    public function test_a_patient_can_book_for_a_family_member_or_friend(AttendeeRelationship $relationship): void
    {
        $patient = User::factory()->create();
        $slot = DoctorSlot::factory()->create();
        $attendee = ['name' => 'Asha Patel', 'relationship' => $relationship->value];

        $this->authenticate($patient);
        $booking = $this->postJson(self::URL, [
            'doctor_slot_id' => $slot->id,
            'booked_for' => 'other',
            'attendee' => $attendee,
        ])->assertCreated()
            ->assertJsonPath('data.booked_for', 'other')
            ->assertJsonPath('data.attendee', $attendee);

        $this->assertDatabaseHas('appointments', [
            'id' => $booking->json('data.id'),
            'patient_id' => $patient->id,
            'booked_for' => 'other',
            'attendee_name' => $attendee['name'],
            'attendee_relationship' => $relationship->value,
        ]);
        $this->assertDatabaseHas('slot_reservations', [
            'appointment_id' => $booking->json('data.id'),
            'doctor_slot_id' => $slot->id,
        ]);
        $this->assertDatabaseCount('users', 2);
    }

    /** @return array<string, array{AttendeeRelationship}> */
    public static function attendeeRelationships(): array
    {
        return [
            'family member' => [AttendeeRelationship::FamilyMember],
            'friend' => [AttendeeRelationship::Friend],
        ];
    }

    public function test_the_attendee_does_not_take_over_booking_ownership_or_confirmation(): void
    {
        $booker = User::factory()->create();
        $attendeeAccount = User::factory()->create(['name' => 'Asha Patel']);
        $slot = DoctorSlot::factory()->create();
        $attendee = ['name' => $attendeeAccount->name, 'relationship' => 'friend'];

        $bookerToken = $this->authenticate($booker);
        $booking = $this->postJson(self::URL, [
            'doctor_slot_id' => $slot->id,
            'patient_id' => $attendeeAccount->id,
            'booked_for' => 'other',
            'attendee' => $attendee,
        ])->assertCreated();
        $appointmentId = $booking->json('data.id');

        $this->assertDatabaseHas('appointments', ['id' => $appointmentId, 'patient_id' => $booker->id]);
        self::assertSame($appointmentId, $booker->notifications()->sole()->data['appointment_id']);
        self::assertSame(0, $attendeeAccount->notifications()->count());

        $this->authenticate($attendeeAccount);
        $this->postJson(self::URL."/{$appointmentId}/cancel", ['reason' => 'Change of plans.'])->assertForbidden();

        Auth::forgetGuards();
        $this->withToken($bookerToken)->postJson(self::URL."/{$appointmentId}/cancel", ['reason' => 'Change of plans.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.booking_reference', $booking->json('data.booking_reference'))
            ->assertJsonPath('data.attendee', $attendee);
        $this->assertDatabaseMissing('slot_reservations', ['appointment_id' => $appointmentId]);
    }

    public function test_only_a_receptionist_assigned_to_the_doctor_can_read_the_attendee_details(): void
    {
        $booker = User::factory()->create();
        $assignedReceptionist = User::factory()->receptionist()->create();
        $otherReceptionist = User::factory()->receptionist()->create();
        $slot = DoctorSlot::factory()->create();
        $slot->doctor->receptionists()->attach($assignedReceptionist);

        $this->authenticate($booker);
        $booking = $this->postJson(self::URL, [
            'doctor_slot_id' => $slot->id,
            'booked_for' => 'other',
            'attendee' => ['name' => 'Asha Patel', 'relationship' => 'family_member'],
        ])->assertCreated();
        $appointmentUrl = self::URL.'/'.$booking->json('data.id');

        $this->authenticate($otherReceptionist);
        $this->getJson($appointmentUrl)->assertForbidden();

        $this->authenticate($assignedReceptionist);
        $this->getJson($appointmentUrl)->assertOk()
            ->assertJsonPath('data.booked_for', 'other')
            ->assertJsonPath('data.attendee.name', 'Asha Patel')
            ->assertJsonPath('data.attendee.relationship', 'family_member');
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('invalidAttendeeInputs')]
    public function test_invalid_attendee_input_is_rejected_without_creating_a_booking(array $input, string $field): void
    {
        $patient = User::factory()->create();
        $slot = DoctorSlot::factory()->create();
        $this->authenticate($patient);

        $this->postJson(self::URL, ['doctor_slot_id' => $slot->id, ...$input])
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('slot_reservations', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidAttendeeInputs(): array
    {
        $attendee = ['name' => 'Asha Patel', 'relationship' => 'friend'];

        return [
            'unsupported booking type' => [['booked_for' => 'someone_else'], 'booked_for'],
            'null booking type' => [['booked_for' => null], 'booked_for'],
            'missing attendee' => [['booked_for' => 'other'], 'attendee'],
            'attendee is a string' => [['booked_for' => 'other', 'attendee' => 'Asha Patel'], 'attendee'],
            'blank name' => [['booked_for' => 'other', 'attendee' => [...$attendee, 'name' => '   ']], 'attendee.name'],
            'non-string name' => [['booked_for' => 'other', 'attendee' => [...$attendee, 'name' => 123]], 'attendee.name'],
            'name is too long' => [
                ['booked_for' => 'other', 'attendee' => [...$attendee, 'name' => str_repeat('a', 121)]],
                'attendee.name',
            ],
            'missing relationship' => [['booked_for' => 'other', 'attendee' => ['name' => 'Asha Patel']], 'attendee.relationship'],
            'invalid relationship' => [
                ['booked_for' => 'other', 'attendee' => [...$attendee, 'relationship' => 'unknown']],
                'attendee.relationship',
            ],
            'unexpected attendee property' => [
                ['booked_for' => 'other', 'attendee' => [...$attendee, 'user_id' => 123]],
                'attendee',
            ],
            'attendee on a self booking' => [['booked_for' => 'self', 'attendee' => $attendee], 'attendee'],
            'attendee without an explicit other choice' => [['attendee' => $attendee], 'attendee'],
        ];
    }

    private function authenticate(User $user): string
    {
        Auth::forgetGuards();
        $token = $user->createToken('appointment')->plainTextToken;
        $this->withToken($token);

        return $token;
    }
}
