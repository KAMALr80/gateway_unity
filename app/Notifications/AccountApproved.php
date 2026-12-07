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
 * #13: sent when an administrator approves a customer account (User::approve() reports the change; an account
 * that was already approved gets nothing). Links to the storefront's sign-in page when FRONTEND_URL is set.
 */
class AccountApproved extends Notification implements ShouldQueueAfterCommit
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
        $login = StoreContact::frontendUrl('/login');

        $message = (new MailMessage)
            ->subject('Your wholesale account has been approved')
            ->greeting("Hello {$notifiable->name},")
            ->line("Good news: your wholesale account with {$store['name']} has been approved.")
            ->line('You can now sign in to see wholesale prices and place orders.');

        if ($login) {
            $message->action('Sign in', $login);
        }

        return $message
            ->line('Sign in with the email address you registered with and your password. If you have forgotten it, use "Forgot password" on the sign-in page.')
            ->lines(AccountApplicationReceived::contactLines($store))
            ->salutation("Thank you,\n\n{$store['name']}");
    }
}
