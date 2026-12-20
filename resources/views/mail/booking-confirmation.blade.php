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
    @else
        <p>Your appointment with {{ $doctorName }} is confirmed.</p>
    @endif
    @if ($type !== \App\Enums\AppointmentNotificationType::Cancelled)
        <p>It starts at {{ $startsAt }} and ends at {{ $endsAt }} (UTC).</p>
    @endif
    <p>Your booking reference is <strong>{{ $bookingReference }}</strong>.</p>
</body>
</html>
