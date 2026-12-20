<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendBookingConfirmation;
use App\Models\DoctorSlot;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AppointmentEmailDeliveryTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'array',
            'queue.default' => 'database',
            'queue.connections.database.connection' => config('database.default'),
            'queue.connections.database.table' => 'jobs',
            'queue.connections.database.queue' => 'default',
        ]);
    }

    public function test_a_delivery_uses_no_transaction_and_completed_notification_is_sent_once(): void
    {
        $booking = $this->book();
        $transactionLevels = [];
        Event::listen(MessageSending::class, static function () use (&$transactionLevels): void {
            $transactionLevels[] = DB::transactionLevel();
        });

        $this->runWorker();
        (new SendBookingConfirmation($booking['notificationId']))->handle();

        self::assertSame([0], $transactionLevels);
        $this->assertDeliveryCompleted($booking['notificationId']);
    }

    public function test_a_transport_failure_releases_the_claim_and_the_queue_retries_once(): void
    {
        $this->freezeSecond();
        $booking = $this->book();
        $attempts = 0;
        $subjects = [];
        Event::listen(MessageSending::class, static function () use (&$attempts): void {
            if (++$attempts === 1) {
                throw new RuntimeException('Mail transport temporarily unavailable.');
            }
        });
        Event::listen(MessageSent::class, static function (MessageSent $event) use (&$subjects): void {
            $subjects[] = $event->message->getSubject();
        });

        $this->runWorker();

        $this->assertDatabaseHas('notifications', [
            'id' => $booking['notificationId'],
            'email_claim_token' => null,
            'email_claim_expires_at' => null,
            'email_processed_at' => null,
        ]);
        $this->assertDatabaseHas('jobs', ['attempts' => 1, 'available_at' => now()->addSeconds(30)->timestamp]);
        self::assertSame([], $subjects);

        $this->travel(30)->seconds();
        $this->runWorker();
        (new SendBookingConfirmation($booking['notificationId']))->handle();

        self::assertSame(2, $attempts);
        self::assertSame(['Appointment booking confirmation'], $subjects);
        $this->assertDeliveryCompleted($booking['notificationId']);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    #[DataProvider('abandonedClaims')]
    public function test_scheduler_recovers_an_expired_claim_once_within_the_retry_budget(int $previousFailures, bool $shouldRetry): void
    {
        $this->freezeSecond();
        $booking = $this->book();
        DB::table('jobs')->delete();
        DB::table('notifications')->where('id', $booking['notificationId'])->update([
            'email_claim_token' => (string) Str::uuid(),
            'email_claim_expires_at' => now()->addMinute(),
            'email_delivery_failures' => $previousFailures,
        ]);

        $this->artisan('booking:retry-confirmations')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);

        $this->travel(1)->minute();
        $this->artisan('booking:retry-confirmations')->assertSuccessful();
        $this->artisan('booking:retry-confirmations')->assertSuccessful();

        $this->assertDatabaseHas('notifications', [
            'id' => $booking['notificationId'],
            'email_claim_token' => null,
            'email_claim_expires_at' => null,
            'email_delivery_failures' => $previousFailures + 1,
        ]);
        $this->assertDatabaseCount('jobs', $shouldRetry ? 1 : 0);

        if ($shouldRetry) {
            $this->runWorker();
            $this->assertDeliveryCompleted($booking['notificationId']);
        }
    }

    /** @return array<string, array{int, bool}> */
    public static function abandonedClaims(): array
    {
        return [
            'retry available' => [0, true],
            'retry budget exhausted' => [2, false],
        ];
    }

    #[DataProvider('appointmentChanges')]
    public function test_a_slow_delivery_does_not_block_a_booking_change_or_allow_a_duplicate(string $action, string $subject): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            self::markTestSkipped('This race verifies MySQL row locks across queue and HTTP connections.');
        }

        $booking = $this->book();
        $target = DoctorSlot::factory()->for($booking['slot']->availability, 'availability')->create([
            'starts_at' => $booking['slot']->ends_at,
            'ends_at' => $booking['slot']->ends_at->addHour(),
        ]);
        $payload = $action === 'cancel'
            ? ['reason' => 'Plans changed.']
            : ['target_slot_id' => $target->id];
        $subjects = [];
        Event::listen(MessageSending::class, static function (MessageSending $event) use (&$subjects): void {
            $subjects[] = $event->message->getSubject();
        });
        $input = new InputStream();
        $worker = $this->mailWorker($input);
        $lockWait = (int) DB::scalar('select @@SESSION.innodb_lock_wait_timeout');
        DB::statement('set session innodb_lock_wait_timeout = 2');

        try {
            $worker->start();
            $reachedTransport = $worker->waitUntil(static fn (string $type, string $output): bool =>
                $type === Process::OUT && str_contains($output, 'mail-in-flight:'));
            self::assertTrue($reachedTransport, 'The queue worker did not reach the mail transport.');
            self::assertStringContainsString('mail-in-flight:0', $worker->getOutput());

            (new SendBookingConfirmation($booking['notificationId']))->handle();
            self::assertSame([], $subjects);

            $this->postJson("/api/appointments/{$booking['appointmentId']}/{$action}", $payload)
                ->assertOk()
                ->assertJsonPath('data.status', $action === 'cancel' ? 'cancelled' : 'scheduled')
                ->assertJsonPath('data.doctor_slot_id', $action === 'cancel' ? $booking['slot']->id : $target->id);
            self::assertTrue($worker->isRunning());
            $this->assertDatabaseHas('notifications', [
                'id' => $booking['notificationId'],
                'email_processed_at' => null,
            ]);

            $input->write("continue\n");
            $input->close();
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            self::assertSame(1, substr_count($worker->getOutput(), 'mail-delivered'));
        } finally {
            $input->close();
            $worker->stop(1);
            DB::statement('set session innodb_lock_wait_timeout = '.$lockWait);
        }

        $this->assertDeliveryCompleted($booking['notificationId']);
        $this->assertDatabaseCount('jobs', 1);
        $this->runWorker();

        self::assertSame([$subject], $subjects);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    /** @return array<string, array{string, string}> */
    public static function appointmentChanges(): array
    {
        return [
            'cancellation' => ['cancel', 'Appointment cancelled'],
            'reschedule' => ['reschedule', 'Appointment rescheduled'],
        ];
    }

    /** @return array{slot: DoctorSlot, appointmentId: int, notificationId: string} */
    private function book(): array
    {
        $patient = User::factory()->create();
        $slot = DoctorSlot::factory()->create();
        $booking = $this->withToken($patient->createToken('booking')->plainTextToken)
            ->postJson('/api/appointments', ['doctor_slot_id' => $slot->id])
            ->assertCreated();

        return [
            'slot' => $slot,
            'appointmentId' => $booking->json('data.id'),
            'notificationId' => $patient->notifications()->sole()->id,
        ];
    }

    private function runWorker(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'default', '--once' => true])
            ->assertSuccessful();
    }

    private function assertDeliveryCompleted(string $notificationId): void
    {
        $notification = DB::table('notifications')->where('id', $notificationId)->sole();
        self::assertNotNull($notification->email_processed_at);
        self::assertNull($notification->email_claim_token);
        self::assertNull($notification->email_claim_expires_at);
    }

    private function mailWorker(InputStream $input): Process
    {
        $connection = DB::connection()->getConfig();

        return new Process(
            [PHP_BINARY, base_path('tests/Support/appointment-mail-worker.php')],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'mysql',
                'DB_URL' => 'null',
                'DB_HOST' => (string) $connection['host'],
                'DB_PORT' => (string) $connection['port'],
                'DB_DATABASE' => (string) $connection['database'],
                'DB_USERNAME' => (string) $connection['username'],
                'DB_PASSWORD' => (string) $connection['password'],
                'DB_SOCKET' => (string) ($connection['unix_socket'] ?? ''),
                'CACHE_STORE' => 'array',
                'QUEUE_CONNECTION' => 'database',
                'DB_QUEUE_CONNECTION' => 'mysql',
                'DB_QUEUE_TABLE' => 'jobs',
                'MAIL_MAILER' => 'array',
            ],
            $input,
            30,
        );
    }
}
