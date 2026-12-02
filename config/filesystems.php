<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application. Just store away!
    |
    */

    'default' => env('FILESYSTEM_DRIVER', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Here you may configure as many filesystem "disks" as you wish, and you
    | may even configure multiple disks of the same driver. Defaults have
    | been setup for each driver as an example of the required options.
    |
    | Supported Drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app'),
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            // A write that fails (no credentials, no permission) throws, so the
            // upload is rolled back and the person is told, instead of a saved
            // record pointing at a file that never reached the bucket.
            'throw' => true,
            // Photo thumbnails: the ronda-thumbnails Lambda (aws/lambda/thumbnails)
            // writes a small JPEG of each uploaded photo to thumbs/<key>, and
            // `php artisan thumbs:backfill` asks it for photos that have none.
            // It runs in the bucket's region, AWS_DEFAULT_REGION.
            'thumbnails_function' => env('THUMBNAILS_FUNCTION', 'ronda-thumbnails'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

        /*
    |--------------------------------------------------------------------------
    | S3 File Access Link Expiration
    |--------------------------------------------------------------------------
    |
    | Here you specify the expiry of the file after the link to S3 was generated.
    |
    */

    'expiry' => [
        'time_unit' => env('AWS_EXPIRY_TIME_UNIT', 'minute'),
        'duration' => env('AWS_EXPIRY_DURATION', 60),
    ]
];
