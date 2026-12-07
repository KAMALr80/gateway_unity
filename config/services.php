<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // The storefront endpoint that drops its cached homepage (see FrontendRevalidator). The storefront address is
    // app.frontend_url (FRONTEND_URL); the secret must equal REVALIDATE_SECRET on the storefront.
    'frontend' => [
        'revalidate_secret' => env('FRONTEND_REVALIDATE_SECRET'),
        // The homepage config the storefront reads (its NEXT_PUBLIC_HOMEPAGE_CLIENT). Customer emails take the
        // store name, phone and email from its site settings (App\Support\StoreContact).
        'client_key' => env('FRONTEND_CLIENT_KEY', 'unity-web'),
    ],

    'erp' => [
        'order_webhook_url' => env('ERP_ORDER_WEBHOOK_URL'),
        // Tax quotes for the cart. Unset: the order URL with "/orders" replaced by "/tax".
        'tax_url' => env('ERP_TAX_URL'),
        'webhook_secret' => env('ERP_WEBHOOK_SECRET'),
        // An order needs a state (the account's, else the address's): the ERP's state taxes depend on it.
        'require_state' => (bool) env('ORDERS_REQUIRE_STATE', true),
        // Out-of-stock products can go in the cart and be ordered (a backorder); the ERP gets them as a draft.
        'allow_out_of_stock' => (bool) env('ORDERS_ALLOW_OUT_OF_STOCK', true),
        'internal_key' => env('INTERNAL_API_KEY'),
    ],

];
