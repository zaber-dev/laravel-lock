<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Lock Driver
    |--------------------------------------------------------------------------
    |
    | This option controls the default locking driver that will be used by
    | the package when no specific driver is specified in your lock queries.
    |
    | Supported: "cache", "database"
    |
    */

    'default' => env('LOCK_DRIVER', 'cache'),

    /*
    |--------------------------------------------------------------------------
    | Lock Storage Drivers
    |--------------------------------------------------------------------------
    |
    | Here you may configure the settings for each locking storage driver.
    |
    */

    'drivers' => [

        'cache' => [
            'store' => env('LOCK_CACHE_STORE', null),
            'prefix' => 'lock:',
        ],

        'database' => [
            'table' => 'locks',
            'connection' => env('LOCK_DB_CONNECTION', null),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Lock Events & Diagnostics
    |--------------------------------------------------------------------------
    |
    | This option toggles whether the package will dispatch typed Laravel
    | events during lock acquisitions, releases, failures, and expirations.
    |
    */

    'events' => [
        'dispatch' => true,
    ],

];
