<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\AppointmentNotificationType;
use App\Enums\AppointmentStatus;
use App\Mail\BookingConfirmationMail;
use App\Models\Appointment;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class SendBookingConfirmation implements ShouldQueue
{
    use Queueable;

    public const string NOTIFICATION_TYPE = AppointmentNotificationType::Confirmed->value;

    private const int MAX_FAILED_BATCHES = 3;

    public int $tries = 3;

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
        DB::transaction(function (): void {
            $notification = DatabaseNotification::query()->lockForUpdate()->find($this->notificationId);
            $type = $notification ? AppointmentNotificationType::tryFrom($notification->type) : null;

            if ($type === null || $notification->email_processed_at !== null) {
                return;
            }

            $data = $notification->data;
            $appointment = Appointment::query()->with('slot.doctor')->lockForUpdate()->find($data['appointment_id'] ?? null);
            $patient = $notification->notifiable;
            $expectedStatus = $type === AppointmentNotificationType::Cancelled
                ? AppointmentStatus::Cancelled
                : AppointmentStatus::Scheduled;

            if ($patient instanceof User && $appointment instanceof Appointment
                && $appointment->patient_id === $patient->getKey()
                && $appointment->notification_version === ($data['appointment_version'] ?? 0)
                && $appointment->status === $expectedStatus) {
                Mail::to($patient)->send(new BookingConfirmationMail(
                    $appointment->booking_reference,
                    $appointment->slot->doctor->name,
                    $appointment->slot->starts_at->toIso8601String(),
                    $appointment->slot->ends_at->toIso8601String(),
                    $type,
                ));
            }

            $notification->forceFill(['email_processed_at' => now(), 'email_dispatch_pending' => false])->save();
        });
    }

    public function failed(Throwable $exception): void
    {
        DB::transaction(function (): void {
            $notification = DatabaseNotification::query()->lockForUpdate()->find($this->notificationId);

            if (!$notification || $notification->email_processed_at !== null || $notification->email_dispatch_pending) {
                return;
            }

            $failures = $notification->email_delivery_failures + 1;
            $notification->forceFill([
                'email_delivery_failures' => $failures,
                'email_dispatch_pending' => $failures < self::MAX_FAILED_BATCHES,
                'email_retry_at' => now()->addMinutes(5),
            ])->save();
        });
    }
}
