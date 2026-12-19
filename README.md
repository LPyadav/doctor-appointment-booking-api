# Doctor Appointment Booking API

Laravel REST API assessment for doctor availability and patient appointments. The application includes a MySQL schema and Sanctum authentication for seeded doctor and patient accounts.

## Local setup

Requirements are PHP 8.3 or later, Composer 2.8 or later, and MySQL with PDO MySQL enabled. The default fast test suite also uses PDO SQLite.

1. Create a local MySQL database named `doctor_appointment_booking` and grant a local database user access to it.
2. Run `composer install`.
3. Copy `.env.example` to `.env`. Set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` for your MySQL instance.
4. Run `php artisan key:generate` and `php artisan migrate --seed`.
5. Run `php artisan serve` and open `/up` to check that the application starts.

### Demo data

The local seeder creates one doctor, two patients and four 60-minute slots from 09:00 to 13:00 UTC on the next calendar day. Reseeding preserves existing accounts and availability, including edited windows and previously removed slots.

| Account | Role |
| --- | --- |
| `doctor@appointments.test` | Doctor |
| `patient@appointments.test` | Patient |
| `second.patient@appointments.test` | Patient |

The local demo password is `appointment-demo-password`.

## Authentication

Send `email` and `password` as JSON to `POST /api/login`. The response returns `data.token`, `data.token_type`, and `data.expires_at`. Use the token in the `Authorization: Bearer <token>` header on protected requests.

| Method and path | Success | Behavior |
| --- | --- | --- |
| `POST /api/login` | `200` | Issue a token valid for 24 hours. Login is limited to 10 requests per minute per IP. |
| `GET /api/me` | `200` | Return the authenticated account's ID, name, email, and assigned role. |
| `POST /api/logout` | `204` | Revoke the token supplied in the request. |

Invalid credentials and missing, invalid, expired, or revoked tokens return `401`. Malformed login input returns `422` and requests above the login limit return `429`. Account roles come from the database. The assessment uses seeded accounts for sign-in.

## Dated doctor availability

| Method and path | Role | Success |
| --- | --- | --- |
| `PUT /api/me/availability/dates/{date}` | Doctor | `200` with the saved window |
| `GET /api/doctors/{doctor}/slots?date=YYYY-MM-DD` | Patient | `200` with available slots in start order, 50 per page |

Send `start_time` and `end_time` in `HH:mm` format and `slot_duration_minutes` as a positive integer. The date in the URL is a UTC date and must be today or later. Each doctor can save one same-day window per date. A window can start earlier today, but only complete slots starting strictly in the future are published. Slot timestamps are returned as ISO 8601 with a UTC offset. Omit the listing's `date` filter to browse all upcoming slots.

Schedule saves lock the doctor and reconcile affected slots in ascending ID order in one transaction. Repeating a save preserves IDs for unchanged slots. Changed or removed slots are withdrawn, and an active reservation blocks any overlapping replacement. Existing appointments keep their original slot and booking reference. The published-start index allows a replacement at the same start time without reactivating a withdrawn ID.

The API uses `401` for missing or invalid credentials, `403` for a caller with the wrong role, `404` for an unknown doctor, and `422` for invalid input. A pre-existing schedule with multiple windows on the requested date or a cross-date window returns `409` so the dated save preserves that schedule.

## Book an appointment

A signed-in patient submits `doctor_slot_id` as JSON to `POST /api/appointments`. The `201` response includes the booking reference, doctor, slot, UTC start and end times, and the appointment's `scheduled` status. The patient comes from the authenticated account.

The booking transaction locks the doctor before the slot, then rechecks publication, start time, and the current reservation. It saves the appointment and reservation together. A withdrawn, started, or reserved slot returns `409`. A missing, malformed, or unknown slot ID returns `422`.

## Cancel an appointment

The patient who owns the appointment sends a non-blank `reason` of up to 500 characters to `POST /api/appointments/{appointment}/cancel`. Cancellation is allowed strictly before the appointment's start time. The `200` response preserves the booking reference and includes `cancelled` status, the UTC cancellation time, and the saved reason.

Cancellation locks the doctor, appointment, and affected slots in ascending slot ID order. It saves the cancellation and releases the reservation in one transaction. The current schedule determines which intervals become bookable again. A withdrawn slot ID stays withdrawn. When its time is eligible again, the schedule publishes a new slot ID.

The API returns `403` for a caller who cannot cancel the appointment, `404` for an unknown appointment, `422` for an invalid reason, and `409` for a started, previously cancelled, or otherwise inconsistent booking.

## Reschedule an appointment

The patient who owns a scheduled appointment sends `target_slot_id` as JSON to `POST /api/appointments/{appointment}/reschedule`. The target must be a different, published, unreserved future slot for the same doctor. The owner can move the appointment only before its scheduled start. To change doctors, cancel the existing appointment and book a new one.

The service locks the doctor, appointment, and affected slots in ascending slot ID order. It moves the appointment and its existing reservation in one transaction. The `200` response keeps the booking reference and shows the new time. A failed move rolls back and leaves the original reservation active. The old time becomes bookable again only when it is still in the future and the current schedule allows it. A withdrawn slot ID stays withdrawn.

The API returns `403` for a caller who cannot reschedule the appointment, `404` for an unknown appointment, and `422` for missing or invalid input, the current slot, or a different doctor's slot. A started or cancelled appointment, or a target slot that is withdrawn, started, or taken, returns `409`.

## Booking confirmation

The booking transaction saves a pending confirmation notification alongside the appointment and reservation. The notification stores the booking reference, doctor, and UTC slot times. After the booking commits, a separate transaction clears the pending flag and writes the email job to the database queue. An enqueue failure rolls back that handoff and leaves the booking successful. The pending record can be retried, and each notification is handed off to the queue once. A rolled-back or rejected booking leaves no confirmation job.

For local verification, keep `QUEUE_CONNECTION=database` and `MAIL_MAILER=log` from `.env.example`. Use the application's database connection for the database queue so the pending flag and job share a transaction. Run `php artisan queue:work database` to process jobs and `php artisan schedule:work` to retry pending confirmations every minute. To retry immediately, run `php artisan booking:retry-confirmations`. The worker reads the saved notification and writes the simulated email to the application log.

## Database design

- Doctor availability stores a dated window and a configurable duration. Slots belong to the same doctor as their availability window. The application and MySQL sessions use UTC.
- The slot publication migration preserves withdrawn rows. A rollback can restore the old unique doctor/start index while historical starts remain unique. Once a replacement shares a historical start, the rollback stops before dropping publication data.
- An appointment has an internal ID and a unique ULID booking reference. Cancellation can retain its status, timestamp and reason after releasing the slot.
- `slot_reservations` stores current occupancy. Separate unique indexes on `doctor_slot_id` and `appointment_id` enforce one active reservation per slot and per appointment.
- A composite foreign key ties a reservation to its appointment's current slot. Its update cascade moves the reservation with the appointment and lets the target uniqueness constraint reject conflicts.
- Booking confirmation uses Laravel's existing notification and job tables. Job payloads carry the notification ID, and the worker reads the booking details from the saved record.

## Verification

Run `composer check` before committing each story. It validates the Composer lockfile and PSR-4 class paths, checks PSR-12 formatting with Pint, and runs PHPUnit. Tests cover application boot, demo data, token authentication, booking integrity, releasing a slot and rollback of a conflicting slot move.

For MySQL integration testing, create a **dedicated test database**. Set `DB_CONNECTION=mysql`, `DB_DATABASE` and the test database credentials in the shell, then run `php artisan test`. The test suite recreates tables in the selected database.

## Implementation order

The first pass includes Sanctum authentication, dated availability, slot listing, patient-authorized booking, queued confirmation, cancellation, and rescheduling. Weekly hours, breaks, date overrides and rolling generation are the second pass.

For the assessment target of 200 doctors and 10,000 bookings per day, the design uses indexed doctor/date queries and unique reservation keys. The MySQL suite checks that two simultaneous booking requests produce one booking, reservation, and confirmation. It also checks that a booking and a reschedule competing for the same slot produce one winner and that a rejected move preserves the original reservation. Queue workers handle email delivery after the booking commits.
