<?php

declare(strict_types=1);

namespace App\Enums;

enum AppointmentNotificationType: string
{
    case Confirmed = 'appointment-booking-confirmed';
    case Rescheduled = 'appointment-rescheduled';
    case Cancelled = 'appointment-cancelled';
    case SlotWithdrawn = 'appointment-slot-withdrawn';
}
