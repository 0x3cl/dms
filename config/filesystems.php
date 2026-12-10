<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported Drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app'),
            'throw' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
        ],

        /*
         * Uploaded documents and file-manager files.
         *
         * Private, and with no entry in `links` below, so nothing under it is
         * reachable over the web at any URL. Every byte is served by a
         * controller that has already resolved permission — see
         * App\Http\Controllers\FileStreamController.
         *
         * Documents used to live on the `public` disk, which meant every
         * uploaded file was fetchable at /storage/documents/<hash>.pdf with no
         * authorization check at all.
         *
         * `throw => true` on purpose: the `public` disk's silent `false` on a
         * failed write is how a file that was never stored turns into a
         * confusing 404 much later, at download time.
         */
        'documents' => [
            'driver' => 'local',
            'root' => storage_path('app/private/documents'),
            'visibility' => 'private',
            'throw' => true,
        ],

        /*
         * Database dumps and storage archives.
         *
         * A disk of its own, and three reasons it is not the `documents` disk.
         *
         * `files:purge --disk` walks that disk and deletes every byte no row
         * points at — which is exactly what an archive is, so a dump stored
         * there would be swept away by the command whose whole job is to be
         * safe. The `local` disk is no better: it is rooted at
         * storage_path('app'), which *contains* both upload trees, so an
         * archive written there would end up inside the next storage archive.
         * And keeping it separate means the storage archive structurally
         * cannot contain the archive folder, so there is no deny list for
         * anybody to keep in step.
         *
         * Private, with no entry in `links` below: an archive is every row in
         * the application in one file, and the one route that serves one checks
         * a permission and matches the requested name against
         * BackupArchive::PATH_PATTERN first.
         *
         * `throw => true`, for the reason the documents disk gives: a silent
         * `false` on a failed write is how a backup nobody took turns into a
         * confusing absence weeks later, when somebody needs it.
         */
        'backups' => [
            'driver' => 'local',
            'root' => storage_path('app/private/backups'),
            'visibility' => 'private',
            'throw' => true,
        ],

        /*
         * The off-site mirror. Registered lazily by a `Storage::extend` call in
         * AppServiceProvider, so nothing here is resolved — and no Google
         * library is touched — until something actually asks for this disk.
         *
         * Its credentials are a database row rather than env, because the
         * account is connected by an administrator through an OAuth consent
         * screen; see App\Models\GoogleDriveSetting.
         */
        'google' => [
            'driver' => 'google',
            'throw' => true,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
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

];
