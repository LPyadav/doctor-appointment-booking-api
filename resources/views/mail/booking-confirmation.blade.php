<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Appointment booking confirmation</title>
</head>
<body>
    @if ($type === \App\Enums\AppointmentNotificationType::Cancelled)
        <p>Your appointment with {{ $doctorName }} was cancelled.</p>
    @elseif ($type === \App\Enums\AppointmentNotificationType::Rescheduled)
        <p>Your appointment with {{ $doctorName }} was rescheduled.</p>
    @elseif ($type === \App\Enums\AppointmentNotificationType::SlotWithdrawn)
        <p>{{ $doctorName }} changed their schedule. Your booking is still active. Please contact the clinic or reschedule to an available slot.</p>
    @else
        <p>Your appointment with {{ $doctorName }} is confirmed.</p>
    @endif
    @if ($type !== \App\Enums\AppointmentNotificationType::Cancelled)
        <p>It starts at {{ $startsAt }} and ends at {{ $endsAt }} in {{ $timezone }}.</p>
    @endif
    <p>Your booking reference is <strong>{{ $bookingReference }}</strong>.</p>
</body>
</html>
