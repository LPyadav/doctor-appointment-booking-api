<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

Event::listen(MessageSending::class, static function (): void {
    fwrite(STDOUT, 'mail-in-flight:'.DB::transactionLevel().PHP_EOL);
    fflush(STDOUT);

    if (trim((string) fgets(STDIN)) !== 'continue') {
        throw new RuntimeException('The test did not release the mail transport.');
    }
});

Event::listen(MessageSent::class, static function (): void {
    fwrite(STDOUT, "mail-delivered\n");
});

exit($kernel->call('queue:work', ['connection' => 'database', '--queue' => 'default', '--once' => true]));
