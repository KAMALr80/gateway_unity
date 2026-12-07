<?php

namespace App\Support;

use App\Models\HomepageConfig;

/**
 * The store's name and contact details for customer emails: the storefront's site settings in the CMS
 * (Admin → Homepage, the config the storefront reads: services.frontend.client_key), falling back to the mail
 * "from" name. Nothing here is made up; a value the CMS does not have is left out of the email.
 */
class StoreContact
{
    /** @return array{name: string, phone: ?string, email: ?string} */
    public static function get(): array
    {
        $settings = HomepageConfig::where('client_key', config('services.frontend.client_key'))
            ->where('is_active', true)
            ->value('site_settings');
        $settings = is_array($settings) ? $settings : (json_decode((string) $settings, true) ?: []);

        $text = fn (string $key) => is_string($settings[$key] ?? null) && trim($settings[$key]) !== '' ? trim($settings[$key]) : null;
        $email = $text('email');

        return [
            'name'  => $text('site_name') ?? (config('mail.from.name') ?: config('app.name')),
            'phone' => $text('phone'),
            'email' => $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
        ];
    }

    /** A storefront page, or null while FRONTEND_URL is not set (the email then has no link). */
    public static function frontendUrl(string $path = ''): ?string
    {
        $base = rtrim((string) config('app.frontend_url'), '/');

        return $base === '' ? null : $base.'/'.ltrim($path, '/');
    }
}
