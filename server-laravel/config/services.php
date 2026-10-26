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

    // Powers DocumentAiService's case-document scanning to assist
    // arbitrator assignment. Entirely optional - left blank, the feature
    // silently no-ops rather than erroring.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-sonnet-5'),
    ],

    // Powers ClamAvScanner (ScanDocumentJob). Unlike anthropic above, this
    // is NOT optional in the same way - left blank, every upload fails
    // closed at 'error' and stays undownloadable rather than being treated
    // as clean. CLAMAV_BINARY can point at clamscan (simple, reloads the
    // signature database per call) or clamdscan (talks to a running
    // clamd - much faster under real upload volume).
    'clamav' => [
        'binary' => env('CLAMAV_BINARY', '/usr/bin/clamscan'),
        'timeout' => env('CLAMAV_TIMEOUT', 60),
    ],

];
