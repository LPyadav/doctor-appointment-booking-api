<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';

/** @var Illuminate\Foundation\Http\Kernel $kernel */
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

DB::connection()->beforeExecuting(static function (string $query): void {
    if (str_contains($query, 'users') && str_ends_with($query, 'for update')) {
        fwrite(STDOUT, "doctor-lock-ready\n");
        fflush(STDOUT);
    }
});

$appointmentId = isset($argv[2]) ? (int) $argv[2] : null;
$path = $appointmentId === null ? '/api/appointments' : "/api/appointments/{$appointmentId}/reschedule";
$slotField = $appointmentId === null ? 'doctor_slot_id' : 'target_slot_id';

$request = Request::create($path, 'POST', server: [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.trim(stream_get_contents(STDIN)),
], content: json_encode([$slotField => (int) $argv[1]], JSON_THROW_ON_ERROR));

$response = $kernel->handle($request);
$kernel->terminate($request, $response);

fwrite(STDOUT, json_encode([
    'status' => $response->getStatusCode(),
    'body' => json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR),
], JSON_THROW_ON_ERROR).PHP_EOL);
