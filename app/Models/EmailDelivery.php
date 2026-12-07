<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * What happened to one customer email (see the email_deliveries migration):
 *
 *   queued  handed to the queue; not sent yet (a worker must run)
 *   sent    accepted by the configured mailer. With SMTP that means the provider accepted it, not that it reached
 *           the inbox; with the "log" mailer it was only written to the log
 *   failed  the mailer refused it, or every retry failed
 *   skipped the account had no usable address
 *
 * Recording never gets in the way of the email or of what triggered it: errors here are swallowed (the email itself
 * is still logged by CustomerNotifier when it fails).
 */
class EmailDelivery extends Model
{
    public const QUEUED = 'queued';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    protected $fillable = ['notification_id', 'type', 'user_id', 'order_id', 'status', 'mailer', 'error', 'queued_at', 'sent_at', 'failed_at'];

    protected function casts(): array
    {
        return ['queued_at' => 'datetime', 'sent_at' => 'datetime', 'failed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function typeOf(Notification $notification): string
    {
        return class_basename($notification);
    }

    /** A queued email: one row per notification id. */
    public static function recordQueued(object $notifiable, Notification $notification, ?int $orderId = null): void
    {
        self::quietly(fn () => self::updateOrCreate(['notification_id' => $notification->id], [
            'type' => self::typeOf($notification),
            'user_id' => self::userId($notifiable),
            'order_id' => $orderId,
            'status' => self::QUEUED,
            'queued_at' => now(),
        ]));
    }

    /** Accepted by the mailer. A synchronous email (password reset) has no queued row yet, so it is created here. */
    public static function recordSent(object $notifiable, Notification $notification): void
    {
        self::quietly(function () use ($notifiable, $notification) {
            $values = ['status' => self::SENT, 'sent_at' => now(), 'error' => null, 'mailer' => (string) config('mail.default')];
            $row = $notification->id ? self::where('notification_id', $notification->id)->first() : null;
            $row
                ? $row->update($values)
                : self::create($values + ['notification_id' => $notification->id, 'type' => self::typeOf($notification), 'user_id' => self::userId($notifiable)]);
        });
    }

    public static function recordFailed(?object $notifiable, Notification $notification, Throwable|string $error): void
    {
        self::quietly(function () use ($notifiable, $notification, $error) {
            $values = ['status' => self::FAILED, 'failed_at' => now(), 'error' => self::safeError($error), 'mailer' => (string) config('mail.default')];
            $row = $notification->id ? self::where('notification_id', $notification->id)->first() : null;
            $row
                ? $row->update($values)
                : self::create($values + ['notification_id' => $notification->id, 'type' => self::typeOf($notification), 'user_id' => self::userId($notifiable)]);
        });
    }

    /** A synchronous email that threw before Laravel gave it an id (e.g. the password reset link). */
    public static function recordFailedSend(?User $user, string $type, Throwable $error): void
    {
        self::quietly(fn () => self::create([
            'type' => $type,
            'user_id' => $user?->getKey(),
            'status' => self::FAILED,
            'failed_at' => now(),
            'error' => self::safeError($error),
            'mailer' => (string) config('mail.default'),
        ]));
    }

    public static function recordSkipped(object $notifiable, Notification $notification): void
    {
        self::quietly(fn () => self::updateOrCreate(['notification_id' => $notification->id], [
            'type' => self::typeOf($notification),
            'user_id' => self::userId($notifiable),
            'status' => self::SKIPPED,
            'error' => 'The account has no valid email address.',
        ]));
    }

    /** The error for admins: class and message, any email address replaced, cut to the column. */
    public static function safeError(Throwable|string $error): string
    {
        $text = $error instanceof Throwable ? class_basename($error).': '.$error->getMessage() : $error;
        $text = (string) preg_replace('/[^\s<>"\'@]+@[^\s<>"\'@]+\.[^\s<>"\'@]+/u', '[address]', $text);

        return mb_strimwidth(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, 500, '…');
    }

    private static function userId(?object $notifiable): ?int
    {
        return $notifiable instanceof User ? (int) $notifiable->getKey() : null;
    }

    private static function quietly(callable $write): void
    {
        try {
            $write();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
