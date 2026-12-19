<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendBookingConfirmation;
use App\Models\Appointment;
use App\Models\DoctorSlot;
use App\Models\SlotReservation;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ConcurrentAppointmentBookingTest extends TestCase
{
    use DatabaseMigrations;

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
        $results = $this->runConcurrentRequests($slot->doctor_id, [
            $this->appointmentWorker($slot, $firstPatient),
            $this->appointmentWorker($slot, $secondPatient),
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
        $rescheduleWorker = $this->appointmentWorker($target, $owner, $appointment);

        config([
            'queue.connections.database.connection' => DB::getDefaultConnection(),
            'queue.connections.database.table' => 'jobs',
        ]);

        try {
            $newAppointmentId = DB::transaction(function () use ($bookingToken, $target, $rescheduleWorker): int {
                $booking = $this->withToken($bookingToken)
                    ->postJson('/api/appointments', ['doctor_slot_id' => $target->getKey()])
                    ->assertCreated()
                    ->assertJsonPath('data.doctor_slot_id', $target->getKey());
                $this->assertDatabaseCount('jobs', 0);

                // The booking holds the doctor lock until this outer transaction commits.
                $rescheduleWorker->start();
                $this->waitForDoctorLock($rescheduleWorker);

                return $booking->json('data.id');
            });

            $reschedule = $this->appointmentResult($rescheduleWorker);
        } finally {
            $rescheduleWorker->stop(1);
        }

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
                    $this->waitForDoctorLock($worker);
                }
            });

            return array_map($this->appointmentResult(...), $workers);
        } finally {
            foreach ($workers as $worker) {
                $worker->stop(1);
            }
        }
    }

    private function waitForDoctorLock(Process $worker): void
    {
        $reachedLock = $worker->waitUntil(static fn (string $type, string $output): bool =>
            $type === Process::OUT && str_contains($output, 'doctor-lock-ready'));

        self::assertTrue($reachedLock, 'An appointment worker did not reach the doctor lock.');
    }

    private function appointmentWorker(DoctorSlot $slot, User $patient, ?Appointment $appointment = null): Process
    {
        $database = DB::connection()->getConfig();
        $command = [PHP_BINARY, base_path('tests/Support/booking-request-worker.php'), (string) $slot->getKey()];

        if ($appointment !== null) {
            $command[] = (string) $appointment->getKey();
        }

        return new Process(
            $command,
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
            $patient->createToken('concurrent-booking')->plainTextToken,
            30,
        );
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function appointmentResult(Process $worker): array
    {
        self::assertSame(0, $worker->wait(), 'An appointment worker exited unsuccessfully.');

        $lines = preg_split('/\R/', trim($worker->getOutput()));

        return json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
    }
}
