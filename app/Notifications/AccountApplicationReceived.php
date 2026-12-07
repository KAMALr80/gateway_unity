<?php

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Concerns\SendsOnce;
use App\Support\StoreContact;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * #13: sent once after a customer registers on the storefront. The account is pending: it says the application
 * was received and that prices and ordering come with approval. It never says the account is approved.
 */
class AccountApplicationReceived extends Notification implements ShouldQueueAfterCommit
{
    use Queueable, SendsOnce;

    public int $tries = 3;
    public array $backoff = [60, 300];
    public bool $deleteWhenMissingModels = true;

    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $store = StoreContact::get();

        return (new MailMessage)
            ->subject('We received your wholesale account application')
            ->greeting("Hello {$notifiable->name},")
            ->line("Thank you for applying for a wholesale account with {$store['name']}. Your application has been submitted.")
            ->line('Our team reviews every application. Until your account is approved you cannot sign in, and wholesale prices and ordering are not available.')
            ->line('We will email you as soon as your account has been approved.')
            ->lines(self::contactLines($store))
            ->salutation("Thank you,\n\n{$store['name']}");
    }

    /** "Questions? Please call us at … or email …", with only the contact details the store has set (none: no line). */
    public static function contactLines(array $store, string $intro = 'Questions? Please'): array
    {
        $ways = array_filter([
            $store['phone'] ? "call us at {$store['phone']}" : null,
            $store['email'] ? "email {$store['email']}" : null,
        ]);

        return $ways ? ["{$intro} ".implode(' or ', $ways).'.'] : [];
    }
}
