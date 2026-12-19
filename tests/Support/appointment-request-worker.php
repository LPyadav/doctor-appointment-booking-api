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

$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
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
