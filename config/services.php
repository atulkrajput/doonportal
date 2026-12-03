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

    // "Sign in with Google": the OAuth client ID from Google Cloud Console
    // (APIs & Services > Credentials > OAuth client ID > Web application).
    // Leave empty to hide the Google button. No client secret is needed: the
    // browser gets an ID token and the API checks it with Google.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
    ],

    // Google Search Console, for the "indexed" column of Admin > Listings report.
    // A service account JSON key file (added as a user of the property in Search
    // Console) and the property, e.g. "sc-domain:doonportal.com" or "https://doonportal.com/".
    'search_console' => [
        'credentials' => env('SEARCH_CONSOLE_CREDENTIALS'),
        'site' => env('SEARCH_CONSOLE_SITE'),
    ],

];
