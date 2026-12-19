<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Mail\BookingConfirmationMail;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Mail;

final class SendBookingConfirmation implements ShouldQueue
{
    use Queueable;

    public const string NOTIFICATION_TYPE = 'appointment-booking-confirmed';

    public int $tries = 3;

    public function __construct(public readonly string $notificationId)
    {
    }

    public function handle(): void
    {
        $notification = DatabaseNotification::query()
            ->where('type', self::NOTIFICATION_TYPE)
            ->find($this->notificationId);
        $patient = $notification?->notifiable;

        if (!$patient instanceof User) {
            return;
        }

        $booking = $notification->data;

        Mail::to($patient)->send(new BookingConfirmationMail(
            $booking['booking_reference'],
            $booking['doctor_name'],
            $booking['starts_at'],
            $booking['ends_at'],
        ));
    }
}
