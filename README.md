# Doctor Appointment Booking API

Laravel REST API assessment for doctor availability and patient appointments.

## Local setup

Use PHP 8.3 or later, Composer 2 and a local MySQL database.

1. Run `composer install`.
2. Copy `.env.example` to `.env` and set the MySQL connection values.
3. Run `php artisan key:generate` and `php artisan migrate`.
4. Run `php artisan serve` and open `/up` to verify the application starts.

Run `composer lint` and `composer test` to check the foundation. The test configuration uses SQLite in memory.
