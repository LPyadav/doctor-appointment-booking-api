<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DoctorSlot;
use App\Models\User;
use App\Jobs\SendBookingConfirmation;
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
        $workers = [
            $this->bookingWorker($slot, $firstPatient),
            $this->bookingWorker($slot, $secondPatient),
        ];

        try {
            DB::transaction(function () use ($slot, $workers): void {
                User::query()->lockForUpdate()->findOrFail($slot->doctor_id, ['id']);

                foreach ($workers as $worker) {
                    $worker->start();
                }

                foreach ($workers as $worker) {
                    $reachedLock = $worker->waitUntil(static fn (string $type, string $output): bool =>
                        $type === Process::OUT && str_contains($output, 'doctor-lock-ready'));

                    self::assertTrue($reachedLock, 'A booking worker did not reach the doctor lock.');
                }
            });

            $results = array_map($this->bookingResult(...), $workers);
        } finally {
            foreach ($workers as $worker) {
                $worker->stop(1);
            }
        }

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

    private function bookingWorker(DoctorSlot $slot, User $patient): Process
    {
        $database = DB::connection()->getConfig();

        return new Process(
            [PHP_BINARY, base_path('tests/Support/booking-request-worker.php'), (string) $slot->getKey()],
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
    private function bookingResult(Process $worker): array
    {
        self::assertSame(0, $worker->wait(), 'A booking worker exited unsuccessfully.');

        $lines = preg_split('/\R/', trim($worker->getOutput()));

        return json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
    }
}
