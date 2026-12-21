<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AppointmentNotificationType;
use App\Jobs\SendBookingConfirmation;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use LogicException;
use Throwable;

final class BookingConfirmationQueue
{
    public const int MAX_FAILED_BATCHES = 3;

    private const int RETRY_BATCH_SIZE = 100;

    public function enqueuePending(string $notificationId): bool
    {
        try {
            $database = DB::connection();
            $queue = Queue::connection(config('queue.appointment_outbox_connection', 'database'));

            if (!$queue instanceof DatabaseQueue || $queue->getDatabase() !== $database) {
                throw new LogicException('Booking confirmations require the database queue to use the booking connection.');
            }

            return $database->transaction(static function () use ($database, $queue, $notificationId): bool {
                $claimed = $database->table('notifications')
                    ->where('id', $notificationId)
                    ->whereIn('type', array_column(AppointmentNotificationType::cases(), 'value'))
                    ->where('email_dispatch_pending', true)
                    ->whereNull('email_processed_at')
                    ->whereNull('email_claim_token')
                    ->where(static fn ($query) => $query->whereNull('email_retry_at')->orWhere('email_retry_at', '<=', now()))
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
        $expired = $this->expiredClaims()
            ->orderBy('email_claim_expires_at')
            ->orderBy('id')
            ->limit(self::RETRY_BATCH_SIZE)
            ->pluck('id');

        foreach ($expired as $notificationId) {
            $this->scheduleRetry($this->expiredClaims()->whereKey($notificationId), now());
        }

        $pending = DatabaseNotification::query()
            ->whereIn('type', array_column(AppointmentNotificationType::cases(), 'value'))
            ->where('email_dispatch_pending', true)
            ->whereNull('email_processed_at')
            ->whereNull('email_claim_token')
            ->where(static fn ($query) => $query->whereNull('email_retry_at')->orWhere('email_retry_at', '<=', now()))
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

    public function recordFailedDelivery(string $notificationId): void
    {
        $this->scheduleRetry(
            $this->retryableNotifications()->whereKey($notificationId)->whereNull('email_claim_token'),
            now()->addMinutes(5),
        );
    }

    /** @return Builder<DatabaseNotification> */
    private function expiredClaims(): Builder
    {
        return $this->retryableNotifications()->where('email_claim_expires_at', '<=', now());
    }

    /** @return Builder<DatabaseNotification> */
    private function retryableNotifications(): Builder
    {
        return DatabaseNotification::query()
            ->whereIn('type', array_column(AppointmentNotificationType::cases(), 'value'))
            ->whereNull('email_processed_at')
            ->where('email_dispatch_pending', false)
            ->where('email_delivery_failures', '<', self::MAX_FAILED_BATCHES);
    }

    /** @param Builder<DatabaseNotification> $eligible */
    private function scheduleRetry(Builder $eligible, CarbonInterface $retryAt): void
    {
        $exhaustedId = DB::transaction(static function () use ($eligible, $retryAt): ?string {
            $notification = $eligible->lockForUpdate()->first();

            if ($notification === null) {
                return null;
            }

            $failures = $notification->email_delivery_failures + 1;
            $notification->forceFill([
                'email_claim_token' => null,
                'email_claim_expires_at' => null,
                'email_delivery_failures' => $failures,
                'email_dispatch_pending' => $failures < self::MAX_FAILED_BATCHES,
                'email_retry_at' => $retryAt,
            ])->save();

            return $failures === self::MAX_FAILED_BATCHES ? $notification->getKey() : null;
        }, attempts: 3);

        if ($exhaustedId !== null) {
            Log::warning('Appointment email retry budget exhausted.', ['notification_id' => $exhaustedId]);
        }
    }
}
