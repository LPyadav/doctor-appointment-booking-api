<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\SendBookingConfirmation;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use LogicException;
use Throwable;

final class BookingConfirmationQueue
{
    private const int RETRY_BATCH_SIZE = 100;

    public function enqueuePending(string $notificationId): bool
    {
        try {
            $database = DB::connection();
            $queue = Queue::connection('database');

            if (!$queue instanceof DatabaseQueue || $queue->getDatabase() !== $database) {
                throw new LogicException('Booking confirmations require the database queue to use the booking connection.');
            }

            return $database->transaction(static function () use ($database, $queue, $notificationId): bool {
                $claimed = $database->table('notifications')
                    ->where('id', $notificationId)
                    ->where('type', SendBookingConfirmation::NOTIFICATION_TYPE)
                    ->where('email_dispatch_pending', true)
                    ->update(['email_dispatch_pending' => false, 'updated_at' => now()]);

                if ($claimed === 0) {
                    return false;
                }

                // The queue insert and pending flag must commit in the same transaction.
                $queue->push((new SendBookingConfirmation($notificationId))->beforeCommit());

                return true;
            }, attempts: 3);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    public function retryPending(): int
    {
        $pending = DatabaseNotification::query()
            ->where('type', SendBookingConfirmation::NOTIFICATION_TYPE)
            ->where('email_dispatch_pending', true)
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::RETRY_BATCH_SIZE)
            ->pluck('id');
        $queued = 0;

        foreach ($pending as $notificationId) {
            if ($this->enqueuePending($notificationId)) {
                $queued++;
            }
        }

        return $queued;
    }
}
