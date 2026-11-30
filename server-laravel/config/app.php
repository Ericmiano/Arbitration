<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'Laravel'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    // The React SPA's origin - used to build links that go INTO emails
    // (password reset, account setup), since those must point at the
    // frontend, not this API.
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),

    // Absolute path OUTSIDE the public web root where uploaded case
    // documents are stored - matches the Node API's DOCUMENT_STORAGE_PATH.
    // `?:` not a default arg: a blank DOCUMENT_STORAGE_PATH= (as in .env.example) is "" not null.
    'document_storage_path' => env('DOCUMENT_STORAGE_PATH') ?: storage_path('app/documents'),
    'max_upload_mb' => env('MAX_UPLOAD_MB', 25),

    // Target cadence for arbitrator case updates - shared by the reminder
    // job, the "needs update" report section, and the responsiveness
    // scoring component, so all three agree on what "on pace" means.
    'case_update_target_days' => env('CASE_UPDATE_TARGET_DAYS', 90),

    // Recommend-only mode (Nov 2026): the system is used just to recommend and
    // assign arbitrators. Routes marked `full_mode` (documents, hearings,
    // filings, deadlines, outcomes, progress updates, extensions) answer 404 and
    // only AAK staff can sign in. Mirrors RECOMMEND_ONLY in client/src/lib/scope.ts.
    'recommend_only' => filter_var(env('RECOMMEND_ONLY', true), FILTER_VALIDATE_BOOL),

    // Staff (admin/registrar/staff) without an authenticator app get a
    // one-time code by email after their password - the second sign-in step.
    'staff_login_code' => filter_var(env('STAFF_LOGIN_CODE', true), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    'timezone' => 'UTC',

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
