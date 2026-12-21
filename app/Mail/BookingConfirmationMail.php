<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\AppointmentNotificationType;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class BookingConfirmationMail extends Mailable
{
    public function __construct(
        public readonly string $bookingReference,
        public readonly string $doctorName,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly AppointmentNotificationType $type = AppointmentNotificationType::Confirmed,
        public readonly string $timezone = 'UTC',
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: match ($this->type) {
            AppointmentNotificationType::Confirmed => 'Appointment booking confirmation',
            AppointmentNotificationType::Rescheduled => 'Appointment rescheduled',
            AppointmentNotificationType::Cancelled => 'Appointment cancelled',
            AppointmentNotificationType::SlotWithdrawn => 'Doctor schedule changed',
        });
    }

    public function content(): Content
    {
        return new Content(view: 'mail.booking-confirmation');
    }
}
