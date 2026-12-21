<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\BookingConfirmationMail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AppointmentWorkflowTest extends TestCase
{
    use DatabaseMigrations;

    private const string DATE = '2030-01-06';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2030-01-05 12:00:00', 'UTC'));
        config([
            'queue.connections.database.connection' => config('database.default'),
            'queue.connections.database.table' => 'jobs',
            'queue.connections.database.queue' => 'default',
        ]);
        Mail::fake();
    }

    public function test_a_patient_can_book_receive_confirmation_reschedule_and_cancel(): void
    {
        $doctor = User::factory()->doctor()->create();
        $patient = User::factory()->create();
        $this->publishAvailability($doctor);
        $this->authenticate($patient);

        $slotIds = $this->availableSlotIds($doctor);
        self::assertCount(2, $slotIds);
        [$originalSlotId, $targetSlotId] = $slotIds;

        $booking = $this->postJson('/api/appointments', ['doctor_slot_id' => $originalSlotId])
            ->assertCreated()
            ->assertJsonPath('status', 201)
            ->assertJsonPath('message', 'Appointment booked.')
            ->assertJsonPath('data.doctor_slot_id', $originalSlotId);
        $appointmentId = $booking->json('data.id');
        $reference = $booking->json('data.booking_reference');

        self::assertSame([$targetSlotId], $this->availableSlotIds($doctor));
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('jobs', 1);
        Mail::assertNothingSent();

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'default', '--once' => true])
            ->assertSuccessful();

        Mail::assertSent(BookingConfirmationMail::class, static function (BookingConfirmationMail $mail) use (
            $patient,
            $reference,
        ): bool {
            $mail->assertSeeInHtml($reference);

            return $mail->hasTo($patient->email);
        });

        $this->postJson("/api/appointments/{$appointmentId}/reschedule", ['target_slot_id' => $targetSlotId])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('message', 'Appointment rescheduled.')
            ->assertJsonPath('data.id', $appointmentId)
            ->assertJsonPath('data.booking_reference', $reference)
            ->assertJsonPath('data.doctor_slot_id', $targetSlotId);

        self::assertSame([$originalSlotId], $this->availableSlotIds($doctor));

        $this->postJson("/api/appointments/{$appointmentId}/cancel", ['reason' => 'Plans changed.'])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('message', 'Appointment cancelled.')
            ->assertJsonPath('data.booking_reference', $reference)
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancellation_reason', 'Plans changed.');

        self::assertSame($slotIds, $this->availableSlotIds($doctor));
        $this->assertDatabaseHas('appointments', [
            'id' => $appointmentId,
            'doctor_slot_id' => $targetSlotId,
            'booking_reference' => $reference,
            'status' => 'cancelled',
            'cancellation_reason' => 'Plans changed.',
        ]);
        $this->assertDatabaseCount('slot_reservations', 0);
        $this->assertDatabaseCount('notifications', 3);
        $this->assertDatabaseCount('jobs', 2);
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        Mail::assertSentCount(2);
    }

    public function test_a_patient_must_cancel_and_rebook_to_change_doctors(): void
    {
        $firstDoctor = User::factory()->doctor()->create();
        $secondDoctor = User::factory()->doctor()->create();
        $patient = User::factory()->create();
        $this->publishAvailability($firstDoctor, '11:00');
        $this->publishAvailability($secondDoctor, '11:00');
        $this->authenticate($patient);

        [$originalSlotId] = $this->availableSlotIds($firstDoctor);
        [$otherDoctorSlotId] = $this->availableSlotIds($secondDoctor);
        $booking = $this->postJson('/api/appointments', ['doctor_slot_id' => $originalSlotId])->assertCreated();
        $appointmentId = $booking->json('data.id');

        $this->postJson("/api/appointments/{$appointmentId}/reschedule", ['target_slot_id' => $otherDoctorSlotId])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('target_slot_id');

        self::assertSame([], $this->availableSlotIds($firstDoctor));
        self::assertSame([$otherDoctorSlotId], $this->availableSlotIds($secondDoctor));
        $this->assertDatabaseHas('slot_reservations', [
            'appointment_id' => $appointmentId,
            'doctor_slot_id' => $originalSlotId,
        ]);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('jobs', 1);

        $this->postJson("/api/appointments/{$appointmentId}/cancel", ['reason' => 'Changing doctors.'])->assertOk();
        $replacement = $this->postJson('/api/appointments', ['doctor_slot_id' => $otherDoctorSlotId])
            ->assertCreated()
            ->assertJsonPath('data.doctor_id', $secondDoctor->getKey());

        self::assertNotSame($appointmentId, $replacement->json('data.id'));
        self::assertNotSame($booking->json('data.booking_reference'), $replacement->json('data.booking_reference'));
        self::assertSame([$originalSlotId], $this->availableSlotIds($firstDoctor));
        self::assertSame([], $this->availableSlotIds($secondDoctor));
        $this->assertDatabaseCount('appointments', 2);
        $this->assertDatabaseCount('slot_reservations', 1);
        $this->assertDatabaseCount('notifications', 3);
        $this->assertDatabaseCount('jobs', 3);
    }

    private function publishAvailability(User $doctor, string $end = '12:00'): void
    {
        $this->authenticate($doctor);
        $this->putJson('/api/me/availability/dates/'.self::DATE, [
            'start_time' => '10:00',
            'end_time' => $end,
            'slot_duration_minutes' => 60,
        ])->assertOk();
    }

    /** @return list<int> */
    private function availableSlotIds(User $doctor): array
    {
        $response = $this->getJson('/api/doctors/'.$doctor->getKey().'/slots?date='.self::DATE)->assertOk();

        return array_column($response->json('data'), 'id');
    }

    private function authenticate(User $user): void
    {
        Auth::forgetGuards();
        $this->withToken($user->createToken('appointment-workflow')->plainTextToken);
    }
}
