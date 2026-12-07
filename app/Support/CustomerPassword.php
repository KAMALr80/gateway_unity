<?php

namespace App\Support;

/**
 * The one password rule for storefront customers: registration, password reset and password change all use it,
 * and the storefront checks the same minimum before sending. (The admin panel keeps Laravel's stricter
 * Password::defaults() for administrators.)
 */
final class CustomerPassword
{
    public const MIN_LENGTH = 8;

    /** @return list<string> rules for a new password that must be confirmed (`password_confirmation`) */
    public static function rules(): array
    {
        return ['required', 'string', 'min:'.self::MIN_LENGTH, 'confirmed'];
    }
}
