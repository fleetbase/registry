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

    // Sign in with GitHub (Socialite). Shown on the website only when the id and secret are set.
    'github' => [
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'redirect' => env('GITHUB_REDIRECT_URI') ?: rtrim((string) env('APP_URL', 'http://localhost'), '/').'/auth/github/callback',
    ],

    // Sign in with Fleetbase (OpenID Connect; Socialite's `fleetbase` driver). `issuer` is the base
    // URL of the Fleetbase API whose users sign in, and the app is an OAuth app created there.
    // Shown on the website only when the issuer, id and secret are set. `link_by_email` false
    // stops a first Fleetbase sign-in from joining an existing account with the same verified
    // email; that account then connects Fleetbase from its profile.
    'fleetbase' => [
        'issuer' => env('FLEETBASE_OAUTH_ISSUER'),
        'client_id' => env('FLEETBASE_OAUTH_CLIENT_ID'),
        'client_secret' => env('FLEETBASE_OAUTH_CLIENT_SECRET'),
        'redirect' => env('FLEETBASE_OAUTH_REDIRECT_URI') ?: rtrim((string) env('APP_URL', 'http://localhost'), '/').'/auth/fleetbase/callback',
        'link_by_email' => (bool) env('FLEETBASE_OAUTH_LINK_BY_EMAIL', true),
    ],

    // Stripe: Connect Express accounts for publishers, Checkout for buyers, webhooks. Commerce
    // routes answer 503 until `secret` is set. `webhook_secrets` is comma-separated: the platform
    // endpoint's signing secret and the Connect endpoint's (account.updated) when they differ.
    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secrets' => array_values(array_filter(array_map('trim', explode(',', (string) env('STRIPE_WEBHOOK_SECRET', ''))))),
        'webhook_tolerance' => (int) env('STRIPE_WEBHOOK_TOLERANCE', 300),
        // Stripe-Notice headers (test and sandbox only) are advisory; stripe-php raises them as PHP
        // warnings, which Laravel turns into exceptions after the call has already succeeded.
        'suppress_notices' => (bool) env('STRIPE_SUPPRESS_NOTICES', true),
        // The customer portal configuration (bpc_…) subscribers manage their card and invoices
        // with; empty uses the Stripe account's default configuration.
        'portal_configuration' => env('STRIPE_PORTAL_CONFIGURATION'),
    ],

];
