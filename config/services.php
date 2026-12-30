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

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Key the owner's office sends as X-SCHEDULE-FEED-KEY to read /api/staff-schedule.
    // Empty means the feed refuses every call.
    'schedule_feed' => [
        'key' => env('SCHEDULE_FEED_KEY'),
    ],

    // Key the office PC biometrics agent sends as X-BIOMETRICS-FEED-KEY to post punches to
    // /api/biometrics/*. Empty means every biometrics endpoint refuses every call (spec 012).
    'biometrics_feed' => [
        'key' => env('BIOMETRICS_FEED_KEY'),
    ],

    // Key the owner's profit page sends as X-PAYROLL-COST-KEY to read /api/payroll-costs.
    // Empty means the feed refuses every call (spec 028).
    'payroll_cost_feed' => [
        'key' => env('PAYROLL_COST_FEED_KEY'),
    ],

];
