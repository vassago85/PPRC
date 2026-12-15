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

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => env('MAILGUN_SCHEME', 'https'),
    ],

    /*
    | Shooting Sports is the partner site that hosts the pay page and talks
    | to Paystack on PPRC's behalf (see docs/superpowers/specs/
    | 2026-12-15-pprc-partner-payments-design.md). PPRC never holds Paystack
    | keys of its own any more — these four values identify this club to
    | Shooting Sports and verify notifications coming back the other way.
    | Can be overridden at runtime from Site Settings
    | (RuntimeConfigServiceProvider::applyShootingSportsConfig()).
    */
    'shootingsports' => [
        'base_url' => env('SHOOTINGSPORTS_BASE_URL', 'https://shootingsports.co.za'),
        'key_id' => env('SHOOTINGSPORTS_KEY_ID'),
        'signing_secret' => env('SHOOTINGSPORTS_SIGNING_SECRET'),
        'webhook_secret' => env('SHOOTINGSPORTS_WEBHOOK_SECRET'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
    ],

];
