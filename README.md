# Doctor Appointment Booking API

A Laravel 13 JSON API for doctor availability, appointments, and queued appointment emails. The local demo uses MySQL and seeded accounts that sign in through Laravel Sanctum.

[Setup](#local-setup) · [API walkthrough](#api-walkthrough) · [Tests](#verification) · [Scaling](#performance-and-scaling)

## Local setup

**Requirements**

PHP 8.3 or later on the 8.x series, PDO MySQL, Composer 2.8 or later, and MySQL 8.4. Enable PDO SQLite for the default test suite. The examples below use PowerShell 7.

### 1. Create the MySQL database

Run these commands as a MySQL administrator. Choose a local password and use it again in `.env`.

```sql
CREATE DATABASE doctor_appointment_booking CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'appointment_app'@'127.0.0.1' IDENTIFIED BY 'replace-with-local-password';
GRANT ALL PRIVILEGES ON doctor_appointment_booking.* TO 'appointment_app'@'127.0.0.1';
```

### 2. Install dependencies and configure the app

```powershell
git clone https://github.com/LPyadav/doctor-appointment-booking-api.git
cd doctor-appointment-booking-api
composer install
Copy-Item .env.example .env
```

Set these values in `.env`. Match the host, port, and credentials to your MySQL instance. Keep `APP_ENV=local` to seed the demo accounts.

```dotenv
APP_ENV=local
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=doctor_appointment_booking
DB_USERNAME=appointment_app
DB_PASSWORD=replace-with-local-password
QUEUE_CONNECTION=database
MAIL_MAILER=log
```

### 3. Seed the demo and start the server

```powershell
php artisan key:generate
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8000
```

Open `http://127.0.0.1:8000/up` to check for `200 OK`. Leave the server running and use a second terminal in the project directory for the walkthrough.

### Demo accounts

The demo accounts use the local password `appointment-demo-password`.

| Role | Email |
| --- | --- |
| Doctor | `doctor@appointments.test` |
| Patient | `patient@appointments.test` |
| Second patient | `second.patient@appointments.test` |
| Receptionist | `receptionist@appointments.test` |

A fresh seed creates four one-hour slots for tomorrow, from **09:00 to 13:00 UTC**. Reseeding preserves existing accounts and edited availability.

## API walkthrough

Run these steps in order in the same PowerShell session. The examples use a fresh demo database with at least two open slots.

### 1. Sign in as the doctor and patient

Use `POST /api/login` for both accounts. Keep the bearer tokens for the next requests. Tokens expire after 24 hours, and `GET /api/me` returns the doctor ID.

```powershell
$baseUrl = 'http://127.0.0.1:8000'
$demoPassword = 'appointment-demo-password'
$loginRequest = @{
    Uri = "$baseUrl/api/login"
    Method = 'Post'
    ContentType = 'application/json'
}

$doctorBody = @{ email = 'doctor@appointments.test'; password = $demoPassword } | ConvertTo-Json
$patientBody = @{ email = 'patient@appointments.test'; password = $demoPassword } | ConvertTo-Json
$doctorLogin = Invoke-RestMethod @loginRequest -Body $doctorBody
$patientLogin = Invoke-RestMethod @loginRequest -Body $patientBody

$doctorHeaders = @{
    Authorization = "Bearer $($doctorLogin.data.token)"
    Accept = 'application/json'
}
$patientHeaders = @{
    Authorization = "Bearer $($patientLogin.data.token)"
    Accept = 'application/json'
}
$patientJson = @{
    Headers = $patientHeaders
    ContentType = 'application/json'
}
$doctorId = (Invoke-RestMethod "$baseUrl/api/me" -Headers $doctorHeaders).data.id
```

### 2. Publish a window and find two slots

Save the demo window as the doctor. Saving the same window preserves the slot IDs. Then list the slots as the patient and keep the IDs of two available slots.

```powershell
$date = [DateTime]::UtcNow.AddDays(1).ToString('yyyy-MM-dd')
$window = @{
    start_time = '09:00'
    end_time = '13:00'
    slot_duration_minutes = 60
} | ConvertTo-Json
$availabilityRequest = @{
    Uri = "$baseUrl/api/me/availability/dates/$date"
    Method = 'Put'
    Headers = $doctorHeaders
    ContentType = 'application/json'
    Body = $window
}
$availability = Invoke-RestMethod @availabilityRequest

$slotsUrl = "$baseUrl/api/doctors/$doctorId/slots?date=$date"
$slots = (Invoke-RestMethod $slotsUrl -Headers $patientHeaders).data
$slots | Format-Table id, starts_at, ends_at -AutoSize
$firstSlotId = $slots[0].id
$nextSlotId = $slots[1].id
```

The API returns UTC timestamps. PowerShell may display them in your machine's time zone.

### 3. Book the first slot

The booking returns `201 Created`, an appointment ID, and a booking reference. Repeating the same request returns `409 Conflict` and keeps the first booking active.

```powershell
$bookingRequest = @{
    Uri = "$baseUrl/api/appointments"
    Method = 'Post'
    Body = @{ doctor_slot_id = $firstSlotId } | ConvertTo-Json
}
$booking = Invoke-RestMethod @bookingRequest @patientJson -StatusCodeVariable bookingStatus
$appointmentId = $booking.data.id
$appointmentUrl = "$baseUrl/api/appointments/$appointmentId"
$bookingRef = $booking.data.booking_reference
"Booking HTTP $bookingStatus"
$booking.data | Format-List id, booking_reference, doctor_slot_id, status

$duplicate = Invoke-RestMethod @bookingRequest @patientJson -SkipHttpErrorCheck -StatusCodeVariable duplicateStatus
"Repeat booking HTTP $duplicateStatus"
$duplicate.message
```

### 4. Process the confirmation

The successful booking queues one confirmation after the database commit. Run the worker once and look for the booking reference in the simulated email log.

```powershell
php artisan queue:work database --queue=default --once
Select-String -Path storage/logs/laravel.log -Pattern $bookingRef -SimpleMatch | Select-Object -ExpandProperty Line
```

For continuous processing, run `php artisan queue:work database` and `php artisan schedule:work` in separate terminals. The scheduler retries pending queue handoffs every minute. Run `php artisan booking:retry-confirmations` to process pending notifications whose retry time has arrived.

### 5. Move the appointment to the second slot

A successful reschedule returns `200 OK` with the same appointment ID and booking reference. The first slot is available again when the current schedule still allows it.

```powershell
$move = @{ target_slot_id = $nextSlotId } | ConvertTo-Json
$rescheduled = Invoke-RestMethod "$appointmentUrl/reschedule" -Method Post @patientJson -Body $move
$rescheduled.data | Format-List id, booking_reference, doctor_slot_id, status
$slotsAfterMove = (Invoke-RestMethod $slotsUrl -Headers $patientHeaders).data
$slotsAfterMove | Format-Table id, starts_at -AutoSize
```

### 6. Cancel the moved appointment

The response returns `200 OK` with `cancelled` status and the saved reason. In the demo, both slots appear in the available listing again.

```powershell
$reason = @{ reason = 'Plans changed.' } | ConvertTo-Json
$cancelled = Invoke-RestMethod "$appointmentUrl/cancel" -Method Post @patientJson -Body $reason
$cancelled.data | Format-List booking_reference, status, cancelled_at, cancellation_reason
$slotsAfterCancel = (Invoke-RestMethod $slotsUrl -Headers $patientHeaders).data
$slotsAfterCancel | Format-Table id, starts_at -AutoSize
```

## API reference

| Method and path | Caller | Success |
| --- | --- | --- |
| `POST /api/login` | Public | `200` with `data.token`, `data.token_type` and `data.expires_at` |
| `GET /api/me` | Authenticated | `200` with account ID, name, email, and role |
| `POST /api/logout` | Authenticated | `204` after revoking the token used for the request |
| `GET /api/me/receptionists` | Doctor | `200` with the receptionists assigned to that doctor |
| `PUT /api/me/receptionists/{receptionist}` | Doctor | `204` after granting an existing receptionist access |
| `DELETE /api/me/receptionists/{receptionist}` | Doctor | `204` after revoking that doctor's grant |
| `GET /api/me/availability` | Doctor | `200` with their saved weekly schedule, or `404` if they have yet to save one |
| `PUT /api/me/availability` | Doctor | `200` with the saved weekly schedule |
| `PUT /api/me/availability/dates/{date}` | Doctor | `200` with the saved window |
| `GET /api/me/availability/closures` | Doctor | `200` with up to 50 of their closures per page, sorted by date |
| `PUT /api/me/availability/closures/{date}` | Doctor | `201` for a new closure or `200` for an existing closure, with its UTC boundaries |
| `DELETE /api/me/availability/closures/{date}` | Doctor | `204` after removing their closure |
| `GET /api/doctors` | Authenticated | `200` with doctor ID, name, and timezone. Patients see all doctors, doctors see their own entry, and receptionists see assigned doctors. |
| `GET /api/doctors/{doctor}/slots?date=YYYY-MM-DD` | Patient or assigned receptionist | `200` with up to 50 available future slots per page. The date uses the doctor's timezone. |
| `GET /api/doctors/{doctor}/patients?search=Jamie` | Treating doctor or assigned receptionist | `200` with the doctor's patient roster, filtered by name when supplied |
| `POST /api/doctors/{doctor}/patients` | Treating doctor or assigned receptionist | `201` after adding a walk-in with a name and optional `contact_email` |
| `GET /api/appointments` | Patient, doctor, or receptionist | `200` with the patient's own bookings, the doctor's bookings, or bookings for the receptionist's assigned doctors |
| `GET /api/appointments/{appointment}` | Appointment owner, treating doctor, or assigned receptionist | `200` with the booking details |
| `POST /api/appointments` | Patient or assigned receptionist | `201` with the booking reference, booking type, and attendee details when applicable |
| `POST /api/appointments/{appointment}/reschedule` | Appointment owner or assigned receptionist | `200` with the existing booking reference and the slot from `target_slot_id` |
| `POST /api/appointments/{appointment}/cancel` | Appointment owner, treating doctor, or assigned receptionist | `200` with `cancelled_at` and `cancellation_reason`. Send `reason` in the request body. |
| `PATCH /api/appointments/{appointment}/attendance` | Treating doctor or assigned receptionist | `200` after recording `completed` or `no_show`, or resetting to `scheduled` after the appointment ends |

Filter appointment lists with `doctor_id`, `status`, `starts_from` (inclusive), and `starts_before` (exclusive). A plain date such as `2030-01-06` starts at midnight UTC. Use an ISO 8601 timestamp with an offset, such as `2030-01-06T09:00:00+05:30`, for a specific time. Use `sort=starts_at` or `sort=-starts_at` and `per_page=1` to `100` (default 50).

### Response format

Successful JSON responses include `status`, `message`, and `data`. The numeric `status` matches the HTTP status. For example, a new booking returns `201` with the message `Appointment booked.`. Paginated lists also include `links` and `meta`. A `204 No Content` response has an empty body.

API errors use `application/problem+json` and follow [RFC 9457 Problem Details](https://www.rfc-editor.org/rfc/rfc9457.html). The `status` field matches the HTTP status. `detail` describes the error and `message` mirrors it for existing clients. Validation failures also include an `errors` map keyed by field name.

For example, cancelling an appointment without a reason returns HTTP `422`.

```json
{
  "type": "about:blank",
  "title": "Unprocessable Content",
  "status": 422,
  "detail": "The reason field is required.",
  "message": "The reason field is required.",
  "errors": {
    "reason": ["The reason field is required."]
  }
}
```

| Error | When it occurs |
| --- | --- |
| `401 Unauthorized` | Invalid credentials, or a missing, expired, revoked, or invalid token |
| `403 Forbidden` | The account lacks the required role, appointment ownership, or receptionist grant |
| `404 Not Found` | The requested route or resource does not exist |
| `405 Method Not Allowed` | The route exists for another HTTP method. The `Allow` header lists the supported methods. |
| `409 Conflict` | The slot is taken, withdrawn, or has started. It also covers the upcoming booking cap, appointments that can no longer be changed, or conflicting dated windows. Refresh the slot list after a slot conflict. |
| `422 Unprocessable Content` | Invalid input, an unknown slot ID, or a reschedule to the current slot or a different doctor |
| `429 Too Many Requests` | Login exceeds 10 requests per minute per IP address or email, or booking exceeds 20 attempts per minute per signed-in account. See `Retry-After` for the wait time. |
| `500 Internal Server Error` | An unexpected failure occurred. Diagnostic details are logged on the server. |

## Business rules and design decisions

### Booking for yourself or someone else

Send `booked_for: self` or omit `booked_for` to book with your own patient account. Existing bookings use the same self default. A self booking returns `attendee: null`.

To book for a family member or friend, send `booked_for: other` with the attendee's name and relationship. The name is required and limited to 120 characters. The relationship must be `family_member` or `friend`.

```json
{
  "doctor_slot_id": 42,
  "booked_for": "other",
  "attendee": {
    "name": "Asha Patel",
    "relationship": "family_member"
  }
}
```

The patient account owns the booking. The API records the account that made it as `booked_by_user_id`. Older bookings may have an unknown creator. Each patient account can hold up to 10 future scheduled appointments across all doctors, including guest bookings and appointments booked by a receptionist. The cap and booking rate limit are configured in `config/appointments.php`. Self appointments also cannot overlap. Guest names serve as attendee details because different people can share a name.

### Availability and appointment changes

- A doctor sets one window per local date. The editor and slot date filter use the saved weekly timezone, with UTC as the default. Use `HH:mm` and a slot duration in minutes that fits inside the window. The editor rejects ambiguous or nonexistent times during daylight-saving transitions.
- The API stores intervals and returns appointment timestamps in UTC. New dated overrides keep the UTC boundaries of the local day when saved. The migration fills in existing windows with their original UTC day boundaries. Omit the date filter to list all upcoming slots.
- The patient who owns an appointment can cancel or reschedule it strictly before its start. The treating doctor can cancel their own appointments, and assigned receptionists can cancel or reschedule for the patient. There is no minimum notice. Cancel with a non-blank reason of up to 500 characters. To switch doctors, cancel the original appointment and book again.
- After the appointment ends, the treating doctor or assigned receptionist can record or correct attendance. Set attendance back to `scheduled` to undo it. The existing slot reservation stays with the appointment as a record of the slot held.

### Weekly availability

Use `GET /api/me/availability` to load the signed-in doctor's weekly template before editing it. The response uses the same format as `PUT`. A `404` means the doctor can start with a blank form.

The doctor replaces their weekly template with `PUT /api/me/availability`. Send an IANA `timezone`, an optional `slot_duration_minutes` that defaults to 60, and `days` keyed by weekday from `monday` through `sunday`. Each day can contain several non-overlapping working windows. Set a day to an empty list or omit it to mark it as closed.

```json
{
  "timezone": "Asia/Kolkata",
  "days": {
    "sunday": [
      {
        "start_time": "10:00",
        "end_time": "17:00",
        "breaks": [
          { "start_time": "13:00", "end_time": "14:00", "label": "Lunch" }
        ]
      }
    ]
  }
}
```

Breaks use local `HH:mm` times and must fit inside their working window without overlapping.

Laravel's scheduler publishes weekly slots every hour for doctors with a saved schedule. The rolling window covers 30 calendar dates by default, including today in each doctor's timezone. Set `AVAILABILITY_ROLLING_WINDOW_DAYS` to a positive integer to change it. Use `php artisan schedule:work` locally or invoke `php artisan schedule:run` every minute in production. Scheduler instances on multiple servers must share the configured cache for scheduling locks.

Run `php artisan availability:generate-rolling-slots` to fill the rolling window on demand. To publish slots for one doctor and date, use the doctor ID from `GET /api/me` and choose a local date covered by the template.

```powershell
$localDate = '2030-01-06'
php artisan availability:generate-weekly-slots $doctorId $localDate
```

Generation anchors slots to each working window, skips overlaps with breaks or reservations, and publishes future slots in UTC. Slots with missing or ambiguous local times around daylight-saving changes are skipped. Repeat runs preserve eligible slot IDs. Manual dated availability takes precedence for its saved day boundaries.

Saving a changed weekly template withdraws generated slots that no longer fit and keeps confirmed appointments. The next scheduled run publishes revised slots. Run the command on demand to publish them earlier.

### Doctor leave and holidays

Use `PUT /api/me/availability/closures/{date}` with a `YYYY-MM-DD` date and an empty body to close today or a future date. The date uses the doctor's saved weekly timezone, or UTC if they have no weekly schedule. The saved UTC boundaries stay fixed if the weekly timezone changes. Repeating the same request returns the existing closure.

A closure withdraws future slots that overlap the closed interval. Both weekly generation and manual dated availability skip that interval. Confirmed bookings and their reservations stay in place. Patients can still cancel or reschedule before the appointment starts, and the closed interval stays unavailable after release.

Use `GET /api/me/availability/closures` to list saved closures, including past dates. To reopen a date, send `DELETE /api/me/availability/closures/{date}` using the date from the list. A date with no closure belonging to the signed-in doctor returns `404`.

Reopening uses the saved UTC boundaries and the doctor's current availability. Eligible future slots get fresh IDs. Weekly breaks, overlapping closures, and active reservations still apply. Removing a past closure only removes the saved record.

### Receptionist access

The demo receptionist starts without doctor assignments. Sign in as the receptionist and use `GET /api/me` to find the account ID. With the doctor's token, send `PUT /api/me/receptionists/{receptionist}` with that ID and an empty body. The signed-in doctor determines the grant's scope. Each doctor manages their own grants, so the same receptionist can work for more than one doctor.

A receptionist can list, view, create, cancel, reschedule, and record attendance on bookings for assigned doctors. Search `GET /api/doctors/{doctor}/patients` by name to find previous patients and enrolled walk-ins for that doctor. For a new walk-in, send `name` and an optional `contact_email` to `POST /api/doctors/{doctor}/patients`. Use the returned `id` as `patient_id` with `doctor_slot_id` to book. Walk-ins can receive appointment emails at their supplied address. Without a contact address, the notification is stored in the database. Doctors manage their own settings and staff access.

Revoking a grant takes effect for existing tokens. Revocation and appointment edits lock the same doctor row, and the edit checks access again after acquiring that lock.

### Preventing double booking

- An appointment keeps its unique ULID booking reference. Each active reservation points to an appointment and a slot. Separate unique indexes prevent two reservations for one slot and two reservations for one appointment.
- Write transactions lock the doctor first, then an existing appointment when applicable, then the patient when checking their booking cap or self-booking overlap, then affected slots in ascending ID order. The service rechecks time, publication, access, and interval overlap while holding the relevant locks. An active reservation blocks any overlapping slot for that doctor.
- A composite foreign key moves the reservation with the appointment in one transaction. A failed reschedule preserves the original reservation. Cancelling releases the reservation and keeps the appointment record and reason.

### Editing the doctor's schedule

- Schedule edits and closures withdraw affected slots, preserve confirmed appointments, and queue a schedule-change notice for the patient. An appointment shows `slot_withdrawn_at` when its reserved slot was withdrawn. Staff can then contact the patient or cancel the appointment if needed. A confirmed reservation blocks overlapping replacement slots.
- A released interval becomes bookable when it is still in the future and the current schedule permits it. Retired slot IDs stay withdrawn. The published-start index allows a fresh ID at the same start time.
- Rolling back weekly slot generation preserves bookings and installs an insert trigger for the older dated editor. The trigger keeps a new slot unpublished if it overlaps an active reservation that started on a previous UTC date. Reapplying the migration removes the trigger.
- The slot-publication migration can restore the earlier unique doctor/start index during rollback while historical start times remain unique.

### Sending appointment emails

Booking, rescheduling, and cancellation save their notification in the same transaction as the appointment change. After commit, a second transaction queues the email and clears the pending flag on the same database connection. If enqueueing fails, the appointment change stays valid and the notification stays pending for retry.

The worker checks the appointment version and claims the notification in a short database transaction. The commit releases the locks before the worker sends the email, so cancellation and rescheduling can proceed while SMTP is in progress. Emails show times in the doctor's timezone. The latest notice includes the booking reference and supersedes earlier unsent notices.

A mail failure releases the claim so the queue can retry. If a worker stops while holding a claim, the scheduler clears it after its two-minute expiry, counts the failed batch, and requeues the notification if retries remain. Batches that exhaust their queue attempts can be requeued after five minutes, up to three batches in total. The app logs a warning with the notification ID when the retry budget runs out. A retry can send a duplicate if the mail provider accepted the message before the worker recorded it as processed.

Login tokens expire after 24 hours. The API keeps up to ten login tokens per account by default and revokes the oldest when it issues another. Token issuance uses a separate lock from appointment and schedule writes. The scheduler prunes expired Sanctum tokens daily.

## Verification

Run `composer check` with no database overrides for Composer validation, PSR-4, PSR-12 formatting, and the in-memory SQLite suite.

For the MySQL race and integration tests, create a dedicated test database. **Use only this test database. The suite recreates its tables.**

```sql
CREATE DATABASE doctor_appointment_booking_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'appointment_test'@'127.0.0.1' IDENTIFIED BY 'replace-with-test-password';
GRANT ALL PRIVILEGES ON doctor_appointment_booking_test.* TO 'appointment_test'@'127.0.0.1';
```

The rollback tests create a trigger. Use a migration account authorized to create triggers under your server's binary logging policy. A disposable MySQL test server can start with `--skip-log-bin` to run these tests with the schema-scoped account above. [MySQL trigger and binary logging requirements](https://dev.mysql.com/doc/refman/8.4/en/stored-programs-logging.html)

Point a separate terminal at the test database and run the suite.

```powershell
$env:APP_ENV = 'testing'
$env:DB_CONNECTION = 'mysql'
$env:DB_URL = 'null'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '3306'
$env:DB_DATABASE = 'doctor_appointment_booking_test'
$env:DB_USERNAME = 'appointment_test'
$env:DB_PASSWORD = 'replace-with-test-password'
php artisan test
```

GitHub Actions runs the SQLite checks and the MySQL 8.4 suite on PHP 8.3 and 8.5. MySQL verifies concurrent booking, the patient booking cap across doctors, booking versus rescheduling, and both schedule-edit commit orders. The suite also covers role-based access, local dates across UTC midnight, and appointment email rollback, stale delivery, and retry.

## Performance and scaling

The target is **200 doctors and 10,000 bookings per day**, about **0.12 bookings per second** across 24 hours. Size capacity for peak slot releases and requests competing for the same doctor.

| Area | Design and scaling considerations |
| --- | --- |
| Slot reads | The `(doctor_id, published_starts_at)` index supports paginated doctor and date lookups. The unique reservation index supports occupancy checks. Monitor query plans and listing latency. |
| Booking writes | Keep transactions short and write to the MySQL primary. Monitor connection use, lock waits, deadlocks, and `409` rates during peak demand. |
| API capacity | Add stateless API instances behind a load balancer as demand grows. Share Sanctum tokens and reservations through MySQL, and use a shared cache for rate limits. |
| Email capacity | Scale supervised queue workers separately. Monitor job backlog, the oldest pending confirmation, and failed jobs. Keep the queue handoff on the booking database connection so job creation and the pending-flag update stay atomic. |

Load-test slot browsing, booking bursts across multiple doctors, and requests competing for the same doctor. Track percentile latency and queue delay, and verify that each slot still has at most one active reservation.
