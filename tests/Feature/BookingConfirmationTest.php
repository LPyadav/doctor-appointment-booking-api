<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendBookingConfirmation;
use App\Enums\AppointmentNotificationType;
use App\Mail\BookingConfirmationMail;
use App\Models\DoctorSlot;
use App\Models\DoctorWeeklyAvailability;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class BookingConfirmationTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.default' => 'database',
            'queue.connections.database.connection' => config('database.default'),
            'queue.connections.database.table' => 'jobs',
            'queue.connections.database.queue' => 'default',
            'queue.connections.database.after_commit' => true,
        ]);
        Mail::fake();
    }

    public function test_booking_records_the_confirmation_before_commit_and_queues_the_email_after_commit(): void
    {
        $patient = User::factory()->create();
        $slot = DoctorSlot::factory()->create();
        $originalDoctorName = $slot->doctor->name;
        $connection = DB::connection();

        $connection->beginTransaction();

        try {
            $response = $this->withToken($patient->createToken('booking')->plainTextToken)
                ->postJson('/api/appointments', ['doctor_slot_id' => $slot->getKey()])
                ->assertCreated();
            $reference = $response->json('data.booking_reference');
            $notification = $patient->notifications()->sole();

            self::assertSame(SendBookingConfirmation::NOTIFICATION_TYPE, $notification->type);
            self::assertSame([
                'appointment_id' => $response->json('data.id'),
                'appointment_version' => 0,
                'booking_reference' => $reference,
                'doctor_id' => $slot->doctor_id,
                'doctor_name' => $originalDoctorName,
                'starts_at' => $slot->starts_at->toIso8601String(),
                'ends_at' => $slot->ends_at->toIso8601String(),
            ], $notification->data);
            $this->assertDatabaseHas('notifications', [
                'id' => $notification->getKey(),
                'email_dispatch_pending' => true,
            ]);
            $this->assertDatabaseCount('appointments', 1);
            $this->assertDatabaseCount('slot_reservations', 1);
            $this->assertDatabaseCount('jobs', 0);
            Mail::assertNothingSent();

            $connection->commit();
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
        }

        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('notifications', [
            'id' => $notification->getKey(),
            'email_dispatch_pending' => false,
        ]);
        Mail::assertNothingSent();

        $slot->doctor()->update(['name' => 'Updated Doctor Name']);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'default', '--once' => true])
            ->assertSuccessful();

        Mail::assertSent(BookingConfirmationMail::class, static function (BookingConfirmationMail $mail) use (
            $patient,
            $reference,
        ): bool {
            $mail->assertHasSubject('Appointment booking confirmation');
            $mail->assertSeeInHtml($reference);
            $mail->assertSeeInHtml('Updated Doctor Name');

            return $mail->hasTo($patient->email);
        });
        Mail::assertSentCount(1);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_rolling_back_the_booking_removes_the_notification_and_discards_the_job(): void
    {
        $patient = User::factory()->create();
        $slot = DoctorSlot::factory()->create();
        $connection = DB::connection();

        $connection->beginTransaction();

        try {
            $this->withToken($patient->createToken('booking')->plainTextToken)
                ->postJson('/api/appointments', [
                    'doctor_slot_id' => $slot->getKey(),
                    'booked_for' => 'other',
                    'attendee' => ['name' => 'Asha Patel', 'relationship' => 'family_member'],
                ])->assertCreated();
            $this->assertDatabaseHas('appointments', ['booked_for' => 'other', 'attendee_name' => 'Asha Patel']);

            $this->assertDatabaseCount('notifications', 1);
            $this->assertDatabaseCount('jobs', 0);
        } finally {
            $connection->rollBack();
        }

        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('slot_reservations', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('jobs', 0);
        Mail::assertNothingSent();
    }

    public function test_a_rejected_second_booking_creates_no_extra_confirmation_or_job(): void
    {
        $patient = User::factory()->create();
        $otherPatient = User::factory()->create();
        $slot = DoctorSlot::factory()->create();
        $payload = ['doctor_slot_id' => $slot->getKey()];

        $booking = $this->withToken($patient->createToken('booking')->plainTextToken)
            ->postJson('/api/appointments', $payload)
            ->assertCreated();

        Auth::forgetGuards();

        $this->withToken($otherPatient->createToken('booking')->plainTextToken)
            ->postJson('/api/appointments', [
                ...$payload,
                'booked_for' => 'other',
                'attendee' => ['name' => 'Asha Patel', 'relationship' => 'friend'],
            ])->assertConflict();

        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('slot_reservations', 1);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('jobs', 1);
        self::assertSame($booking->json('data.booking_reference'), $patient->notifications()->sole()->data['booking_reference']);
        self::assertSame(0, $otherPatient->notifications()->count());
        Mail::assertNothingSent();
    }

    public function test_booking_succeeds_when_enqueue_fails_and_retry_queues_the_email_once(): void
    {
        $patient = User::factory()->create();
        $slot = DoctorSlot::factory()->create();
        $queueWrites = 0;
        DB::listen(static function (QueryExecuted $query) use (&$queueWrites): void {
            if (preg_match('/^insert into [\x60"]jobs[\x60"]/i', $query->sql) !== 1) {
                return;
            }

            if (++$queueWrites <= 2) {
                throw new RuntimeException('Simulated failure after the queue insert.');
            }
        });

        $booking = $this->withToken($patient->createToken('booking')->plainTextToken)
            ->postJson('/api/appointments', ['doctor_slot_id' => $slot->getKey()])
            ->assertCreated();
        $notification = $patient->notifications()->sole();

        self::assertSame(1, $queueWrites);
        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('slot_reservations', 1);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas('notifications', [
            'id' => $notification->getKey(),
            'email_dispatch_pending' => true,
        ]);

        $this->artisan('booking:retry-confirmations')->assertSuccessful();
        self::assertSame(2, $queueWrites);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas('notifications', [
            'id' => $notification->getKey(),
            'email_dispatch_pending' => true,
        ]);

        $this->artisan('booking:retry-confirmations')->assertSuccessful();
        $this->artisan('booking:retry-confirmations')->assertSuccessful();
        self::assertSame(3, $queueWrites);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('notifications', [
            'id' => $notification->getKey(),
            'email_dispatch_pending' => false,
        ]);

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'default', '--once' => true])
            ->assertSuccessful();
        $this->artisan('booking:retry-confirmations')->assertSuccessful();

        $reference = $booking->json('data.booking_reference');
        Mail::assertSent(BookingConfirmationMail::class, static fn (BookingConfirmationMail $mail): bool =>
            $mail->hasTo($patient->email) && $mail->bookingReference === $reference);
        Mail::assertSentCount(1);
        self::assertSame(3, $queueWrites);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_retry_does_not_enqueue_an_existing_notification_without_a_pending_dispatch(): void
    {
        $patient = User::factory()->create();
        $patient->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => SendBookingConfirmation::NOTIFICATION_TYPE,
            'data' => ['booking_reference' => (string) Str::ulid()],
        ]);

        $this->artisan('booking:retry-confirmations')->assertSuccessful();

        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('jobs', 0);
        Mail::assertNothingSent();
    }

    public function test_queued_confirmation_is_skipped_after_rescheduling_and_the_new_email_is_sent_once(): void
    {
        $patient = User::factory()->create();
        $slot = DoctorSlot::factory()->create();
        DoctorWeeklyAvailability::factory()->for($slot->doctor, 'doctor')->create(['timezone' => 'Asia/Kolkata']);
        $target = DoctorSlot::factory()->for($slot->availability, 'availability')->create([
            'starts_at' => $slot->ends_at,
            'ends_at' => $slot->ends_at->addHour(),
        ]);
        $this->withToken($patient->createToken('booking')->plainTextToken);
        $booking = $this->postJson('/api/appointments', ['doctor_slot_id' => $slot->id])->assertCreated();
        $path = '/api/appointments/'.$booking->json('data.id');
        $this->postJson($path.'/reschedule', ['target_slot_id' => $target->id])->assertOk();

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();
        Mail::assertNothingSent();
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();

        $notice = $patient->notifications()->where('type', AppointmentNotificationType::Rescheduled->value)->sole();
        (new SendBookingConfirmation($notice->id))->handle();
        $reference = $booking->json('data.booking_reference');
        Mail::assertSent(BookingConfirmationMail::class, static function (BookingConfirmationMail $mail) use ($patient, $target, $reference): bool {
            $mail->assertHasSubject('Appointment rescheduled');
            $mail->assertSeeInHtml($target->starts_at->setTimezone('Asia/Kolkata')->format('M j, Y g:i A (P)'));
            $mail->assertSeeInHtml('Asia/Kolkata');
            $mail->assertSeeInHtml($reference);

            return $mail->hasTo($patient->email);
        });
        Mail::assertSentCount(1);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_queued_confirmation_is_skipped_after_cancellation_and_the_cancellation_is_sent(): void
    {
        $patient = User::factory()->create();
        $slot = DoctorSlot::factory()->create();
        $this->withToken($patient->createToken('booking')->plainTextToken);
        $booking = $this->postJson('/api/appointments', ['doctor_slot_id' => $slot->id])->assertCreated();
        $this->postJson('/api/appointments/'.$booking->json('data.id').'/cancel', ['reason' => 'No longer needed.'])
            ->assertOk();

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();
        Mail::assertNothingSent();
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();

        Mail::assertSent(BookingConfirmationMail::class, static function (BookingConfirmationMail $mail) use ($patient): bool {
            $mail->assertHasSubject('Appointment cancelled');

            return $mail->hasTo($patient->email);
        });
        Mail::assertSentCount(1);
    }

    public function test_a_failed_delivery_is_requeued_after_the_delay_and_retry_is_bounded(): void
    {
        Log::spy();
        $this->freezeSecond();
        $patient = User::factory()->create();
        $slot = DoctorSlot::factory()->create();
        $this->withToken($patient->createToken('booking')->plainTextToken)
            ->postJson('/api/appointments', ['doctor_slot_id' => $slot->id])->assertCreated();
        $notification = $patient->notifications()->sole();
        $job = new SendBookingConfirmation($notification->id);

        for ($batch = 1; $batch <= 3; $batch++) {
            self::assertSame(1, DB::table('jobs')->delete());
            $job->failed(new RuntimeException('Mail transport exhausted its attempts.'));
            $this->artisan('booking:retry-confirmations')->assertSuccessful();
            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseHas('notifications', [
                'id' => $notification->id,
                'email_delivery_failures' => $batch,
                'email_dispatch_pending' => $batch < 3,
            ]);

            $this->travel(5)->minutes();
            $this->artisan('booking:retry-confirmations')->assertSuccessful();
            $this->artisan('booking:retry-confirmations')->assertSuccessful();
            $this->assertDatabaseCount('jobs', $batch < 3 ? 1 : 0);
        }

        Mail::assertNothingSent();
        Log::shouldHaveReceived('warning')->once()->with(
            'Appointment email retry budget exhausted.',
            ['notification_id' => $notification->id],
        );
    }

    public function test_closure_preserves_the_reservation_and_sends_one_schedule_change_notice(): void
    {
        $slot = DoctorSlot::factory()->create();
        $patient = User::factory()->create();
        $doctor = $slot->doctor;
        $this->withToken($patient->createToken('booking')->plainTextToken);
        $booking = $this->postJson('/api/appointments', ['doctor_slot_id' => $slot->id])->assertCreated();

        Auth::forgetGuards();
        $this->withToken($doctor->createToken('closure')->plainTextToken);
        $closure = '/api/me/availability/closures/'.$slot->starts_at->toDateString();
        $this->putJson($closure)->assertCreated();
        $this->putJson($closure)->assertOk();
        $this->getJson('/api/appointments/'.$booking->json('data.id'))->assertOk()
            ->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.slot_withdrawn_at', $slot->refresh()->withdrawn_at->toIso8601String());
        $this->assertDatabaseHas('slot_reservations', ['appointment_id' => $booking->json('data.id'), 'doctor_slot_id' => $slot->id]);
        $this->assertDatabaseCount('notifications', 2);

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();
        Mail::assertNothingSent();
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();
        Mail::assertSent(BookingConfirmationMail::class, static function (BookingConfirmationMail $mail) use ($patient, $booking): bool {
            $mail->assertHasSubject('Doctor schedule changed');
            $mail->assertSeeInHtml($booking->json('data.booking_reference'));

            return $mail->hasTo($patient->email);
        });
        Mail::assertSentCount(1);
    }

    public function test_a_walk_in_booking_email_uses_the_supplied_contact_address(): void
    {
        $slot = DoctorSlot::factory()->create();
        $doctor = $slot->doctor;
        $receptionist = User::factory()->receptionist()->create();
        $doctor->receptionists()->attach($receptionist);
        try {
            $this->withToken($receptionist->createToken('receptionist')->plainTextToken);
            $contact = 'visitor@example.test';
            $walkIn = $this->postJson("/api/doctors/{$doctor->id}/patients", ['name' => 'Walk-in', 'contact_email' => $contact])
                ->assertCreated()->json('data.id');
            $this->postJson('/api/appointments', ['doctor_slot_id' => $slot->id, 'patient_id' => $walkIn])->assertCreated();

            $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();
            Mail::assertSent(BookingConfirmationMail::class, static fn (BookingConfirmationMail $mail): bool => $mail->hasTo($contact));
            Mail::assertSentCount(1);
        } finally {
            DB::table('appointments')->where('booked_by_user_id', $receptionist->id)->update(['booked_by_user_id' => null]);
            $receptionist->tokens()->delete();
            $receptionist->delete();
        }
    }
}
