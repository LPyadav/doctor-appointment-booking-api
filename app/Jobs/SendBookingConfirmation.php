<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\AppointmentNotificationType;
use App\Enums\AppointmentStatus;
use App\Mail\BookingConfirmationMail;
use App\Models\Appointment;
use App\Models\User;
use App\Services\BookingConfirmationQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

final class SendBookingConfirmation implements ShouldQueue
{
    use Queueable;

    public const string NOTIFICATION_TYPE = AppointmentNotificationType::Confirmed->value;

    private const int CLAIM_MINUTES = 2;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public readonly string $notificationId)
    {
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(): void
    {
        $claimToken = (string) Str::uuid();
        $delivery = $this->claimDelivery($claimToken);

        if ($delivery === null) {
            return;
        }

        try {
            Mail::to($delivery['recipient'], $delivery['patientName'])->send($delivery['mail']);
        } catch (Throwable $exception) {
            $this->releaseClaim($claimToken);
            throw $exception;
        }

        $this->releaseClaim($claimToken, processed: true);
    }

    /** @return array{recipient: string, patientName: string, mail: BookingConfirmationMail}|null */
    private function claimDelivery(string $claimToken): ?array
    {
        return DB::transaction(function () use ($claimToken): ?array {
            $notification = DatabaseNotification::query()->lockForUpdate()->find($this->notificationId);
            $type = $notification ? AppointmentNotificationType::tryFrom($notification->type) : null;

            if ($type === null || $notification->email_processed_at !== null || $notification->email_dispatch_pending
                || $notification->email_claim_token !== null
                || $notification->email_delivery_failures >= BookingConfirmationQueue::MAX_FAILED_BATCHES) {
                return null;
            }

            $data = $notification->data;
            $appointment = Appointment::query()->with('slot.doctor.weeklyAvailability:id,doctor_id,timezone')
                ->lockForUpdate()->find($data['appointment_id'] ?? null);
            $patient = $notification->notifiable;
            $recipient = $patient instanceof User ? $patient->appointmentEmail() : null;
            $expectedStatus = $type === AppointmentNotificationType::Cancelled
                ? AppointmentStatus::Cancelled
                : AppointmentStatus::Scheduled;

            if (!$patient instanceof User || $recipient === null || !$appointment instanceof Appointment
                || $appointment->patient_id !== $patient->getKey()
                || $appointment->notification_version !== ($data['appointment_version'] ?? 0)
                || $appointment->status !== $expectedStatus) {
                $notification->forceFill(['email_processed_at' => now()])->save();

                return null;
            }

            $notification->forceFill([
                'email_claim_token' => $claimToken,
                'email_claim_expires_at' => now()->addMinutes(self::CLAIM_MINUTES),
            ])->save();

            $slot = $appointment->slot;
            $timezone = $slot->doctor->weeklyAvailability?->timezone ?? 'UTC';

            return [
                'recipient' => $recipient,
                'patientName' => $patient->name,
                'mail' => new BookingConfirmationMail(
                    $appointment->booking_reference,
                    $slot->doctor->name,
                    $slot->starts_at->setTimezone($timezone)->format('M j, Y g:i A (P)'),
                    $slot->ends_at->setTimezone($timezone)->format('M j, Y g:i A (P)'),
                    $type,
                    $timezone,
                ),
            ];
        }, attempts: 3);
    }

    private function releaseClaim(string $claimToken, bool $processed = false): void
    {
        DatabaseNotification::query()->whereKey($this->notificationId)
            ->where('email_claim_token', $claimToken)
            ->update([
                'email_claim_token' => null,
                'email_claim_expires_at' => null,
                ...($processed ? ['email_processed_at' => now()] : []),
            ]);
    }

    public function failed(Throwable $exception): void
    {
        app(BookingConfirmationQueue::class)->recordFailedDelivery($this->notificationId);
    }
}
