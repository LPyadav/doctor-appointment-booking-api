<?php

declare(strict_types=1);

use App\Enums\UserRole;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';

/** @var Illuminate\Foundation\Http\Kernel $kernel */
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

/** @var array{method: string, path: string, payload: array<string, mixed>, token: string, patient_lock_id: int|null, upcoming_limit: int} $input */
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$patientLockId = $input['patient_lock_id'];
config(['appointments.upcoming_limit' => $input['upcoming_limit']]);

DB::connection()->beforeExecuting(static function (string $query, array $bindings) use ($patientLockId): void {
    if (!str_contains($query, 'users') || !str_ends_with($query, 'for update')) {
        return;
    }

    if ($patientLockId !== null
        && (!in_array(UserRole::Patient->value, $bindings, true) || !in_array($patientLockId, $bindings, true))) {
        return;
    }

    fwrite(STDOUT, $patientLockId === null ? "doctor-lock-ready\n" : "patient-lock-ready\n");
    fflush(STDOUT);
});

$request = Request::create($input['path'], $input['method'], server: [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.$input['token'],
], content: json_encode($input['payload'], JSON_THROW_ON_ERROR));

$response = $kernel->handle($request);
$kernel->terminate($request, $response);

fwrite(STDOUT, json_encode([
    'status' => $response->getStatusCode(),
    'body' => json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR),
], JSON_THROW_ON_ERROR).PHP_EOL);
