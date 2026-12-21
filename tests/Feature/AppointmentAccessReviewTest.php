<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Appointment;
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
        $this->useToken($patient);
        $prior = DoctorSlot::factory()->for($slot->availability, 'availability')->create([
            'starts_at' => $slot->ends_at,
            'ends_at' => $slot->ends_at->addHour(),
        ]);
        $priorId = $this->postJson('/api/appointments', ['doctor_slot_id' => $prior->id])->assertCreated()->json('data.id');
        $this->postJson("/api/appointments/{$priorId}/cancel", ['reason' => 'Changed availability.'])->assertOk();

        $this->useToken($receptionist);
        $this->getJson('/api/doctors')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $slot->doctor_id)->assertJsonMissingPath('data.0.email');
        $this->postJson('/api/appointments', ['doctor_slot_id' => $otherSlot->id, 'patient_id' => $patient->id])
            ->assertForbidden();
        $this->postJson('/api/appointments', ['doctor_slot_id' => $slot->id, 'patient_id' => $slot->doctor_id])
            ->assertUnprocessable()->assertJsonValidationErrors('patient_id');
        $booking = $this->postJson('/api/appointments', ['doctor_slot_id' => $slot->id, 'patient_id' => $patient->id])
            ->assertCreated()->assertJsonPath('data.booked_by_user_id', $receptionist->id)->json('data.id');

        $this->assertDatabaseHas('appointments', ['id' => $booking, 'patient_id' => $patient->id, 'booked_by_user_id' => $receptionist->id]);
        self::assertSame(3, $patient->notifications()->count());
        self::assertSame(0, $receptionist->notifications()->count());
        $this->useToken($patient);
        $this->getJson("/api/appointments/{$booking}")->assertOk();
        $this->getJson('/api/doctors')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_staff_can_search_and_enroll_walk_ins_without_disclosing_other_patient_ids(): void
    {
        $slot = DoctorSlot::factory()->create();
        $doctor = $slot->doctor;
        $otherDoctor = User::factory()->doctor()->create();
        $receptionist = User::factory()->receptionist()->create();
        $unrelated = User::factory()->create(['name' => 'Sky Unrelated']);
        $doctor->receptionists()->attach($receptionist);
        $this->useToken($receptionist);
        $roster = "/api/doctors/{$doctor->id}/patients";

        $this->getJson("/api/doctors/{$otherDoctor->id}/patients")->assertForbidden();
        $this->postJson("/api/doctors/{$otherDoctor->id}/patients", ['name' => 'Sky Walk-in'])->assertForbidden();
        $this->postJson($roster, ['name' => 'Sky Walk-in', 'contact_email' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('contact_email');

        $id = $this->postJson($roster, ['name' => 'Sky Walk-in'])
            ->assertCreated()->assertJsonPath('data.walk_in', true)
            ->assertJsonMissingPath('data.email')->json('data.id');
        $this->getJson($roster.'?search=Sky')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);

        $responses = [];
        foreach ([$unrelated->id, $unrelated->id + 1000] as $patientId) {
            $responses[] = $this->postJson('/api/appointments', ['doctor_slot_id' => $slot->id, 'patient_id' => $patientId])
                ->assertUnprocessable()->assertJsonValidationErrors('patient_id')->json('errors.patient_id');
        }
        self::assertSame($responses[0], $responses[1]);

        $this->postJson('/api/appointments', ['doctor_slot_id' => $slot->id, 'patient_id' => $id])
            ->assertCreated()->assertJsonPath('data.booked_by_user_id', $receptionist->id);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $id, 'email_dispatch_pending' => false]);

        $doctor->receptionists()->detach($receptionist);
        $this->getJson($roster)->assertForbidden();
        $this->postJson($roster, ['name' => 'Access revoked'])->assertForbidden();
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
        $this->assertDatabaseHas('slot_reservations', ['appointment_id' => $appointment, 'doctor_slot_id' => $slot->id]);
        $this->patchJson($url, ['status' => 'completed'])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->patchJson($url, ['status' => 'scheduled'])->assertOk()->assertJsonPath('data.status', 'scheduled');
        $this->assertDatabaseHas('slot_reservations', ['appointment_id' => $appointment, 'doctor_slot_id' => $slot->id]);
    }

    public function test_appointment_filters_accept_utc_dates_and_offset_timestamps(): void
    {
        $patient = User::factory()->create();
        $firstStart = CarbonImmutable::parse('2030-01-06 00:00:00', 'UTC');
        $secondStart = $firstStart->addDay();
        $first = DoctorSlot::factory()->create(['starts_at' => $firstStart, 'ends_at' => $firstStart->addHour()]);
        $second = DoctorSlot::factory()->create(['starts_at' => $secondStart, 'ends_at' => $secondStart->addHour()]);
        $appointment = Appointment::factory()->for($patient, 'patient')->for($first, 'slot')->create();
        Appointment::factory()->for($patient, 'patient')->for($second, 'slot')->create();
        $this->useToken($patient);

        $this->getJson('/api/appointments?starts_from=2030-01-06&starts_before=2030-01-07')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $appointment->id);
        $offsetBounds = http_build_query(['starts_from' => '2030-01-06T05:30:00+05:30', 'starts_before' => '2030-01-07']);
        $this->getJson('/api/appointments?'.$offsetBounds)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/appointments?starts_from=2030-01-06&starts_before=2030-01-06')
            ->assertUnprocessable()->assertJsonValidationErrors('starts_before');
    }

    public function test_undoing_legacy_attendance_restores_its_missing_reservation(): void
    {
        $end = CarbonImmutable::now('UTC')->subHour();
        $slot = DoctorSlot::factory()->create(['starts_at' => $end->subHour(), 'ends_at' => $end]);
        $booking = Appointment::factory()->for($slot, 'slot')->create(['status' => 'completed']);
        $this->useToken($slot->doctor);

        $this->patchJson("/api/appointments/{$booking->id}/attendance", ['status' => 'scheduled'])
            ->assertOk()->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.booking_reference', $booking->booking_reference);
        $this->assertDatabaseHas('slot_reservations', ['appointment_id' => $booking->id, 'doctor_slot_id' => $slot->id]);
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
