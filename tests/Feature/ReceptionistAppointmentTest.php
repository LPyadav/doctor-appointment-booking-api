<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\DoctorAvailability;
use App\Models\DoctorSlot;
use App\Models\SlotReservation;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class ReceptionistAppointmentTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_receptionist_lists_and_opens_only_bookings_for_assigned_doctors(): void
    {
        $receptionist = User::factory()->receptionist()->create();
        $doctor = User::factory()->doctor()->create();
        $secondDoctor = User::factory()->doctor()->create();
        $unassignedDoctor = User::factory()->doctor()->create();
        $doctor->receptionists()->attach($receptionist);
        $secondDoctor->receptionists()->attach($receptionist);
        $appointment = $this->bookingFor($doctor);
        $secondAppointment = $this->bookingFor($secondDoctor);
        $unassigned = $this->bookingFor($unassignedDoctor);

        $this->useToken($receptionist->createToken('receptionist')->plainTextToken);
        $this->getJson('/api/appointments')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonFragment(['booking_reference' => $appointment->booking_reference])
            ->assertJsonFragment(['booking_reference' => $secondAppointment->booking_reference])
            ->assertJsonMissing(['booking_reference' => $unassigned->booking_reference]);
        $this->getJson("/api/appointments/{$appointment->id}")->assertOk()
            ->assertJsonPath('data.doctor_id', $doctor->id)
            ->assertJsonPath('data.booking_reference', $appointment->booking_reference);
        $this->getJson("/api/appointments/{$unassigned->id}")->assertForbidden();
    }

    public function test_a_receptionist_can_reschedule_and_cancel_a_booking_for_an_assigned_doctor(): void
    {
        $receptionist = User::factory()->receptionist()->create();
        $doctor = User::factory()->doctor()->create();
        $doctor->receptionists()->attach($receptionist);
        $appointment = $this->bookingFor($doctor);
        $target = $this->nextSlot($appointment);
        $reservationId = $appointment->reservation()->sole()->id;

        $this->useToken($receptionist->createToken('receptionist')->plainTextToken);
        $this->getJson("/api/doctors/{$doctor->id}/slots")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $target->id);
        $this->postJson("/api/appointments/{$appointment->id}/reschedule", ['target_slot_id' => $target->id])
            ->assertOk()
            ->assertJsonPath('data.doctor_slot_id', $target->id)
            ->assertJsonPath('data.booking_reference', $appointment->booking_reference);
        $this->assertDatabaseHas('slot_reservations', [
            'id' => $reservationId,
            'appointment_id' => $appointment->id,
            'doctor_slot_id' => $target->id,
        ]);
        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'patient_id' => $appointment->patient_id]);

        $this->postJson("/api/appointments/{$appointment->id}/cancel", ['reason' => 'Cancelled at patient request.'])
            ->assertOk()
            ->assertJsonPath('data.booking_reference', $appointment->booking_reference)
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancellation_reason', 'Cancelled at patient request.');
        $this->assertDatabaseMissing('slot_reservations', ['appointment_id' => $appointment->id]);
    }

    public function test_booking_reads_require_authentication_and_are_available_to_the_patient_owner(): void
    {
        $appointment = $this->bookingFor(User::factory()->doctor()->create());
        $path = "/api/appointments/{$appointment->id}";

        $this->getJson('/api/appointments')->assertUnauthorized();
        $this->getJson($path)->assertUnauthorized();

        $this->useToken($appointment->patient->createToken('patient')->plainTextToken);
        $this->getJson('/api/appointments')->assertOk()->assertJsonPath('data.0.id', $appointment->id);
        $this->getJson($path)->assertOk()->assertJsonPath('data.id', $appointment->id);
    }

    public function test_a_receptionist_cannot_edit_another_doctors_booking_or_reschedule_to_another_doctor(): void
    {
        $receptionist = User::factory()->receptionist()->create();
        $doctor = User::factory()->doctor()->create();
        $otherDoctor = User::factory()->doctor()->create();
        $doctor->receptionists()->attach($receptionist);
        $appointment = $this->bookingFor($doctor);
        $otherAppointment = $this->bookingFor($otherDoctor);
        $otherSlot = $this->nextSlot($otherAppointment);

        $this->useToken($receptionist->createToken('receptionist')->plainTextToken);
        $this->getJson("/api/doctors/{$otherDoctor->id}/slots")->assertForbidden();
        $this->postJson("/api/appointments/{$otherAppointment->id}/cancel", ['reason' => 'Invalid request.'])
            ->assertForbidden();
        $this->postJson("/api/appointments/{$otherAppointment->id}/reschedule", ['target_slot_id' => $otherSlot->id])
            ->assertForbidden();
        $this->postJson("/api/appointments/{$appointment->id}/reschedule", ['target_slot_id' => $otherSlot->id])
            ->assertUnprocessable()->assertJsonValidationErrors('target_slot_id');

        foreach ([$appointment, $otherAppointment] as $booking) {
            self::assertSame(AppointmentStatus::Scheduled, $booking->refresh()->status);
            $this->assertDatabaseHas('slot_reservations', [
                'appointment_id' => $booking->id,
                'doctor_slot_id' => $booking->doctor_slot_id,
            ]);
        }
        $this->assertDatabaseMissing('slot_reservations', ['doctor_slot_id' => $otherSlot->id]);
    }

    public function test_revoking_access_takes_effect_with_an_existing_token(): void
    {
        $receptionist = User::factory()->receptionist()->create();
        $doctor = User::factory()->doctor()->create();
        $appointment = $this->bookingFor($doctor);
        $doctorToken = $doctor->createToken('doctor')->plainTextToken;
        $receptionistToken = $receptionist->createToken('receptionist')->plainTextToken;
        $grant = "/api/me/receptionists/{$receptionist->id}";
        $booking = "/api/appointments/{$appointment->id}";

        $this->useToken($doctorToken);
        $this->putJson($grant)->assertNoContent();
        $this->useToken($receptionistToken);
        $this->getJson($booking)->assertOk();

        $this->useToken($doctorToken);
        $this->deleteJson($grant)->assertNoContent();
        $this->useToken($receptionistToken);
        $this->getJson('/api/appointments')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($booking)->assertForbidden();
        $this->getJson("/api/doctors/{$doctor->id}/slots")->assertForbidden();
        $this->postJson($booking.'/cancel', ['reason' => 'Cancelled at patient request.'])->assertForbidden();
        $this->postJson($booking.'/reschedule', ['target_slot_id' => $this->nextSlot($appointment)->id])->assertForbidden();
        self::assertSame(AppointmentStatus::Scheduled, $appointment->refresh()->status);
    }

    public function test_a_receptionist_must_identify_a_patient_and_cannot_edit_a_doctors_availability(): void
    {
        $doctor = User::factory()->doctor()->create();
        $receptionist = User::factory()->receptionist()->create();
        $doctor->receptionists()->attach($receptionist);
        $appointment = $this->bookingFor($doctor);
        $target = $this->nextSlot($appointment);
        $date = $target->starts_at->toDateString();

        $this->useToken($receptionist->createToken('receptionist')->plainTextToken);
        $this->postJson('/api/appointments', ['doctor_slot_id' => $target->id])
            ->assertUnprocessable()->assertJsonValidationErrors('patient_id');
        $this->putJson('/api/me/availability', ['timezone' => 'UTC', 'days' => []])->assertForbidden();
        $this->putJson("/api/me/availability/dates/{$date}", [
            'start_time' => '10:00',
            'end_time' => '12:00',
            'slot_duration_minutes' => 60,
        ])->assertForbidden();
        $this->putJson("/api/me/availability/closures/{$date}")->assertForbidden();
        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('doctor_weekly_availabilities', 0);
        $this->assertDatabaseCount('doctor_availability_closures', 0);
    }

    public function test_a_receptionist_cannot_edit_a_booking_that_has_started(): void
    {
        $doctor = User::factory()->doctor()->create();
        $receptionist = User::factory()->receptionist()->create();
        $doctor->receptionists()->attach($receptionist);
        $appointment = $this->bookingFor($doctor);
        $target = $this->nextSlot($appointment);
        $this->travelTo($appointment->slot->starts_at);

        $this->useToken($receptionist->createToken('receptionist')->plainTextToken);
        $this->postJson("/api/appointments/{$appointment->id}/cancel", ['reason' => 'The appointment has started.'])
            ->assertConflict();
        $this->postJson("/api/appointments/{$appointment->id}/reschedule", ['target_slot_id' => $target->id])
            ->assertConflict();

        $this->assertDatabaseHas('slot_reservations', [
            'appointment_id' => $appointment->id,
            'doctor_slot_id' => $appointment->doctor_slot_id,
        ]);
        self::assertSame(AppointmentStatus::Scheduled, $appointment->refresh()->status);
    }

    private function bookingFor(User $doctor): Appointment
    {
        $availability = DoctorAvailability::factory()->for($doctor, 'doctor')->create(['slot_duration_minutes' => 60]);
        $slot = DoctorSlot::factory()->for($availability, 'availability')->create();
        $appointment = Appointment::factory()->for($slot, 'slot')->create();
        SlotReservation::factory()->for($appointment)->create();

        return $appointment->setRelation('slot', $slot);
    }

    private function nextSlot(Appointment $appointment): DoctorSlot
    {
        return DoctorSlot::factory()->for($appointment->slot->availability, 'availability')->create([
            'starts_at' => $appointment->slot->ends_at,
            'ends_at' => $appointment->slot->ends_at->addHour(),
        ]);
    }

    private function useToken(string $token): void
    {
        Auth::forgetGuards();
        $this->withToken($token);
    }
}
