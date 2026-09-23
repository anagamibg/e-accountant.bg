<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Backup directory
    |--------------------------------------------------------------------------
    |
    | Backups are written outside the application directory so a deployment
    | that replaces the code cannot take them with it.
    |
    */

    'path' => env('BACKUP_PATH') ?: base_path('../backups'),

    'keep_days' => max(1, (int) (env('BACKUP_KEEP_DAYS') ?: 14)),

];
