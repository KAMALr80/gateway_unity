<?php

namespace App\Support;

use App\Models\EmailDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends a customer email without letting it break what triggered it: a registration, an approval or an order is
 * already saved when this runs, and a mail or queue failure must not turn it into an error for the customer (they
 * would register or order again). The failure is logged without the address or the email's content.
 *
 * Each email gets a row in email_deliveries (queued, then sent or failed) for the admin email status page.
 */
class CustomerNotifier
{
    public static function send(object $notifiable, Notification $notification, array $context = []): void
    {
        // Laravel keeps an id that is already set, so the queued row and the later "sent" or "failed" match up.
        $notification->id ??= (string) Str::uuid();

        try {
            if ($notification instanceof ShouldQueue) {
                EmailDelivery::recordQueued($notifiable, $notification, isset($context['order_id']) ? (int) $context['order_id'] : null);
            }
            $notifiable->notify($notification);
        } catch (Throwable $e) {
            EmailDelivery::recordFailed($notifiable, $notification, $e);
            Log::error('Customer email could not be sent or queued', $context + [
                'notification' => $notification::class,
                'user_id'      => method_exists($notifiable, 'getKey') ? $notifiable->getKey() : null,
                'error'        => EmailDelivery::safeError($e),
            ]);
        }
    }
}
