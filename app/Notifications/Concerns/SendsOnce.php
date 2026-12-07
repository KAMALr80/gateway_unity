<?php

namespace App\Notifications\Concerns;

use App\Models\EmailDelivery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * For a queued customer email:
 *
 * - it is sent once even when its queue job runs again. A retry (or a worker that dies after the mail went out)
 *   runs the same notification, with the same id, a second time; the first successful send leaves a marker that
 *   the next run sees.
 * - it is skipped, with a log line and without an error, when the account has no usable email address.
 * - its row in email_deliveries follows it: sent once the mailer accepted it, failed when every retry failed,
 *   skipped without an address.
 *
 * A failed send leaves no marker, so the queue's retry still delivers it.
 */
trait SendsOnce
{
    /** How long the "sent" marker is kept: far longer than the job's retries take. */
    protected int $sentMarkerDays = 7;

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if ($channel === 'mail' && ! filter_var($notifiable->routeNotificationFor('mail', $this), FILTER_VALIDATE_EMAIL)) {
            // No address in the log: only which account and which email.
            Log::warning('Customer email skipped: the account has no valid email address', [
                'notification' => static::class,
                'user_id'      => $notifiable->getKey(),
            ]);
            EmailDelivery::recordSkipped($notifiable, $this);

            return false;
        }

        return ! Cache::has($this->sentMarkerKey($channel));
    }

    public function afterSending(object $notifiable, string $channel, mixed $response = null): void
    {
        Cache::put($this->sentMarkerKey($channel), true, now()->addDays($this->sentMarkerDays));
        if ($channel === 'mail') {
            EmailDelivery::recordSent($notifiable, $this);
        }
    }

    /** Called by the queue once every retry has failed (the job is then in failed_jobs and can be retried). */
    public function failed(Throwable $e): void
    {
        EmailDelivery::recordFailed(null, $this, $e);
    }

    private function sentMarkerKey(string $channel): string
    {
        return 'notification-sent:'.$this->id.':'.$channel;
    }
}
