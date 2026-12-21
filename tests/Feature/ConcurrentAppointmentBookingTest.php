<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendBookingConfirmation;
use App\Models\Appointment;
use App\Models\DoctorSlot;
use App\Models\SlotReservation;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ConcurrentAppointmentBookingTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.connections.database.connection' => DB::getDefaultConnection(),
            'queue.connections.database.table' => 'jobs',
        ]);
    }

    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            self::markTestSkipped('Concurrent booking verification requires MySQL row locks.');
        }
    }

    public function test_two_concurrent_booking_requests_produce_one_appointment_and_one_conflict(): void
    {
        $slot = DoctorSlot::factory()->create();
        $firstPatient = User::factory()->create();
        $secondPatient = User::factory()->create();
        $payload = ['doctor_slot_id' => $slot->getKey()];
        $results = $this->runConcurrentRequests($slot->doctor_id, [
            $this->requestWorker($firstPatient, 'POST', '/api/appointments', $payload),
            $this->requestWorker($secondPatient, 'POST', '/api/appointments', $payload),
        ]);

        self::assertEqualsCanonicalizing([201, 409], array_column($results, 'status'));

        $winner = $results[0]['status'] === 201 ? $results[0] : $results[1];
        $loser = $results[0]['status'] === 409 ? $results[0] : $results[1];
        $winnerPatient = $results[0]['status'] === 201 ? $firstPatient : $secondPatient;

        self::assertSame($slot->getKey(), $winner['body']['data']['doctor_slot_id']);
        self::assertSame(
            'This slot is no longer available. Refresh the available slots and try again.',
            $loser['body']['message'],
        );
        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('slot_reservations', 1);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $winnerPatient->getKey(),
            'notifiable_type' => $winnerPatient->getMorphClass(),
            'type' => SendBookingConfirmation::NOTIFICATION_TYPE,
        ]);
        $this->assertDatabaseHas('appointments', [
            'id' => $winner['body']['data']['id'],
            'patient_id' => $winnerPatient->getKey(),
            'doctor_slot_id' => $slot->getKey(),
        ]);
        $this->assertDatabaseHas('slot_reservations', [
            'appointment_id' => $winner['body']['data']['id'],
            'doctor_slot_id' => $slot->getKey(),
        ]);
    }

    public function test_a_committing_booking_rejects_a_concurrent_reschedule_and_keeps_its_original_reservation(): void
    {
        $source = DoctorSlot::factory()->create();
        $target = DoctorSlot::factory()->for($source->availability, 'availability')->create([
            'starts_at' => $source->ends_at,
        ]);
        $owner = User::factory()->create();
        $newPatient = User::factory()->create();
        $appointment = Appointment::factory()->for($owner, 'patient')->for($source, 'slot')->create();
        $reservation = SlotReservation::factory()->for($appointment)->create();
        $bookingToken = $newPatient->createToken('concurrent-booking')->plainTextToken;
        $rescheduleWorker = $this->requestWorker(
            $owner,
            'POST',
            '/api/appointments/'.$appointment->getKey().'/reschedule',
            ['target_slot_id' => $target->getKey()],
        );

        [$booking, $reschedule] = $this->commitWhileWorkerWaits(
            function () use ($bookingToken, $target): TestResponse {
                $response = $this->withToken($bookingToken)
                    ->postJson('/api/appointments', ['doctor_slot_id' => $target->getKey()])
                    ->assertCreated()
                    ->assertJsonPath('data.doctor_slot_id', $target->getKey());
                $this->assertDatabaseCount('jobs', 0);

                return $response;
            },
            $rescheduleWorker,
        );
        $newAppointmentId = $booking->json('data.id');

        self::assertSame(409, $reschedule['status']);
        self::assertSame(
            'This slot is no longer available. Refresh the available slots and try again.',
            $reschedule['body']['message'],
        );
        $this->assertDatabaseCount('appointments', 2);
        $this->assertDatabaseCount('slot_reservations', 2);
        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->getKey(),
            'doctor_slot_id' => $source->getKey(),
            'booking_reference' => $appointment->booking_reference,
            'status' => 'scheduled',
        ]);
        $this->assertDatabaseHas('slot_reservations', [
            'id' => $reservation->getKey(),
            'appointment_id' => $appointment->getKey(),
            'doctor_slot_id' => $source->getKey(),
        ]);
        $this->assertDatabaseHas('slot_reservations', [
            'appointment_id' => $newAppointmentId,
            'doctor_slot_id' => $target->getKey(),
        ]);

        $this->assertDatabaseCount('notifications', 1);
        $notification = $newPatient->notifications()->sole();
        self::assertSame(SendBookingConfirmation::NOTIFICATION_TYPE, $notification->type);
        self::assertSame($newAppointmentId, $notification->data['appointment_id']);

        $this->assertDatabaseCount('jobs', 1);
        $payload = json_decode(DB::table('jobs')->value('payload'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(SendBookingConfirmation::class, $payload['displayName']);
    }

    public function test_concurrent_self_bookings_with_different_doctors_cannot_overlap(): void
    {
        $firstSlot = DoctorSlot::factory()->create();
        $secondSlot = DoctorSlot::factory()->create(['starts_at' => $firstSlot->starts_at]);
        $patient = User::factory()->create();
        $token = $patient->createToken('concurrent-booking')->plainTextToken;
        $worker = $this->requestWorker(
            $patient,
            'POST',
            '/api/appointments',
            ['doctor_slot_id' => $secondSlot->id],
            patientLockId: $patient->id,
        );

        [$booking, $overlap] = $this->commitWhileWorkerWaits(
            fn (): TestResponse => $this->withToken($token)
                ->postJson('/api/appointments', ['doctor_slot_id' => $firstSlot->id])->assertCreated(),
            $worker,
            lock: 'patient',
        );

        self::assertSame(409, $overlap['status']);
        self::assertSame('You already have an overlapping appointment for yourself.', $overlap['body']['message']);
        $this->assertDatabaseHas('slot_reservations', [
            'appointment_id' => $booking->json('data.id'),
            'doctor_slot_id' => $firstSlot->id,
        ]);
        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_a_schedule_edit_committing_first_rejects_a_booking_for_the_withdrawn_slot(): void
    {
        $slot = DoctorSlot::factory()->create();
        $patient = User::factory()->create();
        $editToken = $slot->doctor->createToken('availability-edit')->plainTextToken;
        $path = '/api/me/availability/dates/'.$slot->starts_at->toDateString();
        $window = $this->replacementWindow($slot);
        $bookingWorker = $this->requestWorker($patient, 'POST', '/api/appointments', ['doctor_slot_id' => $slot->getKey()]);

        [, $booking] = $this->commitWhileWorkerWaits(
            fn (): TestResponse => $this->withToken($editToken)->putJson($path, $window)->assertOk(),
            $bookingWorker,
        );

        self::assertSame(409, $booking['status']);
        self::assertNotNull($slot->refresh()->withdrawn_at);
        $replacement = DoctorSlot::query()
            ->where('doctor_id', $slot->doctor_id)
            ->whereNotNull('published_starts_at')
            ->sole();
        self::assertNotSame($slot->getKey(), $replacement->getKey());
        self::assertSame($window['start_time'], $replacement->starts_at->format('H:i'));
        self::assertSame($window['end_time'], $replacement->ends_at->format('H:i'));
        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('slot_reservations', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_concurrent_guest_bookings_cannot_exceed_the_patient_limit_across_doctors(): void
    {
        config(['appointments.upcoming_limit' => 1]);
        $first = DoctorSlot::factory()->create();
        $second = DoctorSlot::factory()->create([
            'starts_at' => $first->ends_at,
            'ends_at' => $first->ends_at->addHour(),
        ]);
        $patient = User::factory()->create();
        $token = $patient->createToken('booking')->plainTextToken;
        $guest = ['booked_for' => 'other', 'attendee' => ['name' => 'Avery', 'relationship' => 'friend']];
        $worker = $this->requestWorker(
            $patient,
            'POST',
            '/api/appointments',
            ['doctor_slot_id' => $second->id] + $guest,
            $patient->id,
        );

        try {
            [, $loser] = $this->commitWhileWorkerWaits(
                fn (): TestResponse => $this->withToken($token)
                    ->postJson('/api/appointments', ['doctor_slot_id' => $first->id] + $guest)->assertCreated(),
                $worker,
                'patient',
            );

            self::assertSame(409, $loser['status']);
            self::assertSame('This account has reached its upcoming booking limit of 1.', $loser['body']['message']);
            $this->assertDatabaseCount('slot_reservations', 1);
        } finally {
            SlotReservation::query()->whereIn('appointment_id', $patient->appointments()->pluck('id'))->delete();
            $patient->appointments()->delete();
        }
    }

    public function test_doctor_login_can_complete_while_the_schedule_lock_is_held(): void
    {
        $doctor = User::factory()->doctor()->create();
        $login = $this->requestWorker($doctor, 'POST', '/api/login', ['email' => $doctor->email, 'password' => 'password']);

        try {
            DB::transaction(function () use ($doctor, $login): void {
                User::query()->lockForUpdate()->findOrFail($doctor->id);
                $login->start();
                $response = $this->workerResponse($login);

                self::assertSame(200, $response['status']);
                self::assertNotEmpty($response['body']['data']['token']);
            });
        } finally {
            $login->stop(1);
        }
    }

    public function test_a_booking_committing_first_keeps_its_reservation_when_availability_changes(): void
    {
        $slot = DoctorSlot::factory()->create();
        $patient = User::factory()->create();
        $bookingToken = $patient->createToken('concurrent-booking')->plainTextToken;
        $scheduleWorker = $this->requestWorker(
            $slot->doctor,
            'PUT',
            '/api/me/availability/dates/'.$slot->starts_at->toDateString(),
            $this->replacementWindow($slot),
        );

        [$booking, $edit] = $this->commitWhileWorkerWaits(
            fn (): TestResponse => $this->withToken($bookingToken)
                ->postJson('/api/appointments', ['doctor_slot_id' => $slot->getKey()])
                ->assertCreated(),
            $scheduleWorker,
        );
        $appointmentId = $booking->json('data.id');

        self::assertSame(200, $edit['status']);
        self::assertSame(60, $edit['body']['data']['slot_duration_minutes']);
        self::assertNotNull($slot->refresh()->withdrawn_at);
        self::assertFalse(DoctorSlot::query()
            ->where('doctor_id', $slot->doctor_id)
            ->whereNotNull('published_starts_at')
            ->exists());
        $this->assertDatabaseHas('appointments', [
            'id' => $appointmentId,
            'doctor_slot_id' => $slot->getKey(),
            'booking_reference' => $booking->json('data.booking_reference'),
            'status' => 'scheduled',
        ]);
        $this->assertDatabaseHas('slot_reservations', [
            'appointment_id' => $appointmentId,
            'doctor_slot_id' => $slot->getKey(),
        ]);
        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('slot_reservations', 1);
        $this->assertDatabaseHas('notifications', ['type' => 'appointment-slot-withdrawn', 'notifiable_id' => $patient->id]);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('jobs', 2);
    }

    public function test_a_date_closure_committing_first_rejects_a_waiting_booking(): void
    {
        $slot = DoctorSlot::factory()->create();
        $patient = User::factory()->create();
        $closureToken = $slot->doctor->createToken('availability-closure')->plainTextToken;
        $date = $slot->starts_at->toDateString();
        $bookingWorker = $this->requestWorker($patient, 'POST', '/api/appointments', ['doctor_slot_id' => $slot->id]);

        [, $booking] = $this->commitWhileWorkerWaits(
            fn (): TestResponse => $this->withToken($closureToken)
                ->putJson('/api/me/availability/closures/'.$date)
                ->assertCreated()->assertJsonPath('data.date', $date),
            $bookingWorker,
        );

        self::assertSame(409, $booking['status']);
        self::assertNotNull($slot->refresh()->withdrawn_at);
        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('slot_reservations', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_booking_committing_first_keeps_its_reservation_when_the_date_closes(): void
    {
        $slot = DoctorSlot::factory()->create();
        $patient = User::factory()->create();
        $bookingToken = $patient->createToken('concurrent-booking')->plainTextToken;
        $date = $slot->starts_at->toDateString();
        $closureWorker = $this->requestWorker($slot->doctor, 'PUT', '/api/me/availability/closures/'.$date, []);

        [$booking, $closure] = $this->commitWhileWorkerWaits(
            fn (): TestResponse => $this->withToken($bookingToken)
                ->postJson('/api/appointments', ['doctor_slot_id' => $slot->id])->assertCreated(),
            $closureWorker,
        );

        $appointmentId = $booking->json('data.id');
        self::assertSame(201, $closure['status']);
        self::assertSame($date, $closure['body']['data']['date']);
        self::assertNotNull($slot->refresh()->withdrawn_at);
        $this->assertDatabaseHas('appointments', [
            'id' => $appointmentId,
            'doctor_slot_id' => $slot->id,
            'booking_reference' => $booking->json('data.booking_reference'),
            'status' => 'scheduled',
        ]);
        $this->assertDatabaseHas('slot_reservations', ['appointment_id' => $appointmentId, 'doctor_slot_id' => $slot->id]);
        $this->assertDatabaseHas('notifications', ['type' => 'appointment-slot-withdrawn', 'notifiable_id' => $patient->id]);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('jobs', 2);
    }

    public function test_reopening_a_date_rejects_a_waiting_booking_with_a_withdrawn_slot_id(): void
    {
        $slot = DoctorSlot::factory()->create();
        $patient = User::factory()->create();
        $doctorToken = $slot->doctor->createToken('availability-closure')->plainTextToken;
        $path = '/api/me/availability/closures/'.$slot->starts_at->toDateString();
        $this->withToken($doctorToken)->putJson($path)->assertCreated();
        $bookingWorker = $this->requestWorker($patient, 'POST', '/api/appointments', ['doctor_slot_id' => $slot->id]);

        try {
            [, $booking] = $this->commitWhileWorkerWaits(
                fn (): TestResponse => $this->deleteJson($path)->assertNoContent(),
                $bookingWorker,
            );

            self::assertSame(409, $booking['status']);
            self::assertNotNull($slot->refresh()->withdrawn_at);
            $replacement = DoctorSlot::query()->where('doctor_id', $slot->doctor_id)
                ->where('published_starts_at', $slot->starts_at)->sole();
            self::assertNotSame($slot->id, $replacement->id);
            $this->assertDatabaseCount('appointments', 0);
            $this->assertDatabaseCount('slot_reservations', 0);
            $this->assertDatabaseCount('notifications', 0);
            $this->assertDatabaseCount('jobs', 0);
        } finally {
            // The migration rollback restores a unique index on every slot's start time.
            DoctorSlot::query()->where('doctor_id', $slot->doctor_id)
                ->where('starts_at', $slot->starts_at)
                ->whereKeyNot($slot->id)
                ->delete();
        }
    }

    public function test_revoking_receptionist_access_rejects_an_edit_waiting_for_the_doctor_lock(): void
    {
        $slot = DoctorSlot::factory()->create();
        $receptionist = User::factory()->receptionist()->create();
        $slot->doctor->receptionists()->attach($receptionist);
        $appointment = Appointment::factory()->for($slot, 'slot')->create();
        $reservation = SlotReservation::factory()->for($appointment)->create();
        $doctorToken = $slot->doctor->createToken('doctor')->plainTextToken;

        try {
            $editWorker = $this->requestWorker(
                $receptionist,
                'POST',
                "/api/appointments/{$appointment->id}/cancel",
                ['reason' => 'Cancelled at patient request.'],
            );
            [, $edit] = $this->commitWhileWorkerWaits(
                fn (): TestResponse => $this->withToken($doctorToken)
                    ->deleteJson("/api/me/receptionists/{$receptionist->id}")->assertNoContent(),
                $editWorker,
            );

            self::assertSame(403, $edit['status']);
            $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'status' => 'scheduled']);
            $this->assertModelExists($reservation);
            $this->assertDatabaseCount('doctor_receptionists', 0);
        } finally {
            $receptionist->tokens()->delete();
            $receptionist->delete();
        }
    }

    /** @return array{start_time: string, end_time: string, slot_duration_minutes: int} */
    private function replacementWindow(DoctorSlot $slot): array
    {
        $start = $slot->starts_at->addMinutes(15);

        return [
            'start_time' => $start->format('H:i'),
            'end_time' => $start->addHour()->format('H:i'),
            'slot_duration_minutes' => 60,
        ];
    }

    /**
     * @param Closure(): TestResponse $firstRequest
     * @return array{TestResponse, array{status: int, body: array<string, mixed>}}
     */
    private function commitWhileWorkerWaits(Closure $firstRequest, Process $worker, string $lock = 'doctor'): array
    {
        try {
            $firstResponse = DB::transaction(function () use ($firstRequest, $worker, $lock): TestResponse {
                $response = $firstRequest();

                // Keep the transaction open until the other request attempts the same lock.
                $worker->start();
                $this->waitForLock($worker, $lock);

                return $response;
            });

            return [$firstResponse, $this->workerResponse($worker)];
        } finally {
            $worker->stop(1);
        }
    }

    /**
     * @param list<Process> $workers
     * @return list<array{status: int, body: array<string, mixed>}>
     */
    private function runConcurrentRequests(int $doctorId, array $workers): array
    {
        try {
            DB::transaction(function () use ($doctorId, $workers): void {
                User::query()->lockForUpdate()->findOrFail($doctorId, ['id']);

                foreach ($workers as $worker) {
                    $worker->start();
                }

                foreach ($workers as $worker) {
                    $this->waitForLock($worker, 'doctor');
                }
            });

            return array_map($this->workerResponse(...), $workers);
        } finally {
            foreach ($workers as $worker) {
                $worker->stop(1);
            }
        }
    }

    private function waitForLock(Process $worker, string $lock): void
    {
        $reachedLock = $worker->waitUntil(static fn (string $type, string $output): bool =>
            $type === Process::OUT && str_contains($output, "{$lock}-lock-ready"));

        self::assertTrue($reachedLock, "An appointment worker did not reach the {$lock} lock.");
    }

    /** @param array<string, mixed> $payload */
    private function requestWorker(
        User $user,
        string $method,
        string $path,
        array $payload,
        ?int $patientLockId = null,
    ): Process {
        $database = DB::connection()->getConfig();
        $input = json_encode([
            'method' => $method,
            'path' => $path,
            'payload' => $payload,
            'token' => $user->createToken('concurrent-appointment')->plainTextToken,
            'patient_lock_id' => $patientLockId,
            'upcoming_limit' => (int) config('appointments.upcoming_limit'),
        ], JSON_THROW_ON_ERROR);

        return new Process(
            [PHP_BINARY, base_path('tests/Support/appointment-request-worker.php')],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'APP_DEBUG' => 'false',
                'DB_CONNECTION' => 'mysql',
                'DB_URL' => 'null',
                'DB_HOST' => (string) $database['host'],
                'DB_PORT' => (string) $database['port'],
                'DB_DATABASE' => (string) $database['database'],
                'DB_USERNAME' => (string) $database['username'],
                'DB_PASSWORD' => (string) $database['password'],
                'DB_SOCKET' => (string) ($database['unix_socket'] ?? ''),
                'CACHE_STORE' => 'array',
                'QUEUE_CONNECTION' => 'database',
                'DB_QUEUE_CONNECTION' => 'mysql',
                'DB_QUEUE_TABLE' => 'jobs',
                'SESSION_DRIVER' => 'array',
            ],
            $input,
            30,
        );
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function workerResponse(Process $worker): array
    {
        self::assertSame(0, $worker->wait(), 'An appointment worker exited unsuccessfully.');

        $lines = preg_split('/\R/', trim($worker->getOutput()));

        return json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
    }
}
