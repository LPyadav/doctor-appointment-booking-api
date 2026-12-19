<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Appointment booking confirmation</title>
</head>
<body>
    <p>Your appointment with {{ $doctorName }} is confirmed.</p>
    <p>It starts at {{ $startsAt }} and ends at {{ $endsAt }} (UTC).</p>
    <p>Your booking reference is <strong>{{ $bookingReference }}</strong>.</p>
</body>
</html>
