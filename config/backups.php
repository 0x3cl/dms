<?php

return [

    /*
    |--------------------------------------------------------------------------
    | The dump binary
    |--------------------------------------------------------------------------
    |
    | Configurable rather than hard-coded because MariaDB 11 ships
    | `mariadb-dump` and no `mysqldump` at all. Assuming the name would make the
    | whole module unusable on a large share of the servers it will meet, and
    | the failure would read as "backups are broken" rather than as "this
    | server calls it something else".
    |
    | `php artisan backups:doctor` says whether whatever is named here is
    | actually on the worker's PATH.
    |
    */

    'mysqldump' => env('BACKUP_MYSQLDUMP', 'mysqldump'),

    /*
    |--------------------------------------------------------------------------
    | How long a dump may take
    |--------------------------------------------------------------------------
    |
    | Ten minutes. This bounds the `mysqldump` process itself, not the job: the
    | job's own timeout is deliberately tighter, and a dump that overruns is
    | killed here with an error on the run's row rather than leaving the worker
    | holding a half-written archive.
    |
    */

    'dump_timeout' => (int) env('BACKUP_DUMP_TIMEOUT', 600),

];
