<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DoctorSlot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class AppointmentAccessReviewTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_patient_and_doctor_can_read_only_their_scoped_bookings(): void
    {
        $firstSlot = DoctorSlot::factory()->create();
        $secondSlot = DoctorSlot::factory()->create();
        $patient = User::factory()->create();
        $anotherPatient = User::factory()->create();

        $this->useToken($patient);
        $first = $this->postJson('/api/appointments', ['doctor_slot_id' => $firstSlot->id])->assertCreated()->json('data.id');
        $this->useToken($anotherPatient);
        $second = $this->postJson('/api/appointments', ['doctor_slot_id' => $secondSlot->id])->assertCreated()->json('data.id');
        $this->getJson('/api/appointments')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second);
        $this->getJson("/api/appointments/{$first}")->assertForbidden();

        $this->useToken($firstSlot->doctor);
        $this->getJson('/api/appointments?status=scheduled&sort=-starts_at&per_page=1')
            ->assertOk()->assertJsonPath('data.0.id', $first)->assertJsonPath('data.0.patient.id', $patient->id)
            ->assertJsonMissingPath('data.0.patient.email');
        $this->getJson('/api/appointments?status=cancelled')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/appointments?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->getJson("/api/appointments/{$second}")->assertForbidden();
    }

    public function test_an_assigned_receptionist_can_book_for_a_patient_and_cannot_book_for_another_doctor(): void
    {
        $slot = DoctorSlot::factory()->create();
        $otherSlot = DoctorSlot::factory()->create();
        $receptionist = User::factory()->receptionist()->create();
        $patient = User::factory()->create();
        $slot->doctor->receptionists()->attach($receptionist);

        $this->useToken($receptionist);
        $this->getJson('/api/doctors')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $slot->doctor_id)->assertJsonMissingPath('data.0.email');
        $this->postJson('/api/appointments', ['doctor_slot_id' => $otherSlot->id, 'patient_id' => $patient->id])
            ->assertForbidden();
        $this->postJson('/api/appointments', ['doctor_slot_id' => $slot->id, 'patient_id' => $slot->doctor_id])
            ->assertUnprocessable()->assertJsonValidationErrors('patient_id');
        $booking = $this->postJson('/api/appointments', ['doctor_slot_id' => $slot->id, 'patient_id' => $patient->id])
            ->assertCreated()->json('data.id');

        $this->assertDatabaseHas('appointments', ['id' => $booking, 'patient_id' => $patient->id]);
        self::assertSame(1, $patient->notifications()->count());
        self::assertSame(0, $receptionist->notifications()->count());
        $this->useToken($patient);
        $this->getJson("/api/appointments/{$booking}")->assertOk();
        $this->getJson('/api/doctors')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_attendance_requires_assigned_staff_and_the_appointment_to_have_ended(): void
    {
        $slot = DoctorSlot::factory()->create();
        $patient = User::factory()->create();
        $receptionist = User::factory()->receptionist()->create();
        $slot->doctor->receptionists()->attach($receptionist);
        $this->useToken($patient);
        $appointment = $this->postJson('/api/appointments', ['doctor_slot_id' => $slot->id])
            ->assertCreated()->json('data.id');
        $url = "/api/appointments/{$appointment}/attendance";
        $this->patchJson($url, ['status' => 'completed'])->assertForbidden();

        $this->useToken($receptionist);
        $this->patchJson($url, ['status' => 'completed'])->assertConflict();
        $this->travelTo($slot->ends_at);
        $this->useToken(User::factory()->doctor()->create());
        $this->patchJson($url, ['status' => 'completed'])->assertForbidden();

        $this->useToken($receptionist);
        $this->patchJson($url, ['status' => 'no_show'])->assertOk()->assertJsonPath('data.status', 'no_show');
        $this->assertDatabaseMissing('slot_reservations', ['appointment_id' => $appointment]);
        $this->patchJson($url, ['status' => 'completed'])->assertConflict();
    }

    public function test_overlapping_slots_cannot_book_an_occupied_doctor_or_the_same_patient_twice(): void
    {
        $start = CarbonImmutable::now('UTC')->addDay()->startOfHour();
        $slot = DoctorSlot::factory()->create(['starts_at' => $start, 'ends_at' => $start->addHour()]);
        $sameDoctorSlot = DoctorSlot::factory()->for($slot->availability, 'availability')->create([
            'starts_at' => $start->addMinutes(30),
            'ends_at' => $start->addMinutes(90),
        ]);
        $otherDoctorSlot = DoctorSlot::factory()->create(['starts_at' => $start, 'ends_at' => $start->addHour()]);
        $patient = User::factory()->create();

        $this->useToken($patient);
        $this->postJson('/api/appointments', ['doctor_slot_id' => $slot->id])->assertCreated();
        $this->postJson('/api/appointments', ['doctor_slot_id' => $otherDoctorSlot->id])->assertConflict();
        $this->getJson("/api/doctors/{$slot->doctor_id}/slots")->assertOk()->assertJsonCount(0, 'data');

        $this->useToken(User::factory()->create());
        $this->postJson('/api/appointments', ['doctor_slot_id' => $sameDoctorSlot->id])->assertConflict();
        $this->assertDatabaseCount('slot_reservations', 1);
    }

    private function useToken(User $user): void
    {
        Auth::forgetGuards();
        $this->withToken($user->createToken('appointment-access-test')->plainTextToken);
    }
}
