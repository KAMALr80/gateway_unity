<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A newsletter sign-up from the storefront (#4). The address is stored normalised; see normalize(). */
class NewsletterSubscriber extends Model
{
    protected $fillable = ['email', 'subscribed_at'];

    protected function casts(): array
    {
        return ['subscribed_at' => 'datetime'];
    }

    /** Trimmed and lower-cased, so "Name@Example.com " and "name@example.com" are one subscriber. */
    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
