<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\BookingConfirmationQueue;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('booking:retry-confirmations')]
#[Description('Queue pending booking confirmations')]
final class RetryBookingConfirmations extends Command
{
    public function handle(BookingConfirmationQueue $confirmations): int
    {
        $queued = $confirmations->retryPending();
        $this->info("Queued {$queued} pending booking confirmation(s).");

        return self::SUCCESS;
    }
}
