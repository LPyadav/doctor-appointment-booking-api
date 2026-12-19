# Doctor Appointment Booking API

Laravel REST API assessment for doctor availability and patient appointments. Epic 1 establishes a reproducible application and MySQL schema.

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

The local demo password is `appointment-demo-password`. Sanctum login and protected appointment endpoints are later stories.

## Database design

- Doctor availability stores a dated window and a configurable duration. Slots belong to the same doctor as their availability window. The application and MySQL sessions use UTC.
- An appointment has an internal ID and a unique ULID booking reference. Cancellation can retain its status, timestamp and reason after releasing the slot.
- `slot_reservations` stores current occupancy. Separate unique indexes on `doctor_slot_id` and `appointment_id` enforce one active reservation per slot and per appointment.
- A composite foreign key ties a reservation to its appointment's current slot. Its update cascade moves the reservation with the appointment and lets the target uniqueness constraint reject conflicts.
- Notification and job tables support a future booking confirmation that is recorded in the booking transaction and queued after commit.

## Verification

Run `composer check` before committing each story. It validates the Composer lockfile and PSR-4 class paths, checks PSR-12 formatting with Pint, and runs PHPUnit. Tests cover application boot, demo data, booking-reference uniqueness, reservation constraints, releasing a slot and rollback of a conflicting slot move.

For MySQL integration testing, create a **dedicated test database**. Set `DB_CONNECTION=mysql`, `DB_DATABASE` and the test database credentials in the shell, then run `php artisan test`. The test suite recreates tables in the selected database.

## Implementation order

The first pass adds Sanctum, dated availability, slot listing, booking, cancellation, rescheduling and queued confirmation. Weekly hours, breaks, date overrides and rolling generation follow in the second pass.

For the assessment target of 200 doctors and 10,000 bookings per day, the design uses indexed doctor/date queries and unique reservation keys. Later stories will verify booking contention with concurrent MySQL requests and keep email delivery outside the request transaction.
