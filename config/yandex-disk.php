<?php

declare(strict_types=1);

/*
 * Yandex Disk for Laravel: the YandexDisk client (container and facade), the "yandex" Storage disk and the
 * yandex-disk:status command. Publishing this file is optional:
 *
 *     php artisan vendor:publish --tag=yandex-disk-config
 */
return [
    // OAuth token of Yandex ID with Disk rights. Keep it in .env, never in this file. It is read only when the
    // client or the disk is first used, so the application boots without it.
    'token' => env('YANDEX_DISK_TOKEN'),

    // Root of the "yandex" disk: "app:/" is the application folder (all a token with the app_folder right can
    // reach); "disk:/" or "disk:/Backups" for the whole Disk ("/Backups" means "disk:/Backups"). A root must start
    // with app:/, disk:/ or /: a bare "backups" is refused, as it would silently mean the whole Disk.
    'root' => env('YANDEX_DISK_ROOT', 'app:/'),

    // What Storage::delete() and deleteDirectory() do: false deletes for good, as other disks do; true moves to the
    // Trash. The SDK itself (resources()->delete()) moves to the Trash unless told otherwise.
    'trash' => env('YANDEX_DISK_TRASH', false),

    // Repetitions of API requests: reading ones on 429, 5xx and network errors, changing ones only on 429.
    // Pauses grow exponentially from base_delay up to max_delay seconds; a longer Retry-After fails at once.
    // attempts = 1 sends every request once.
    'retry' => [
        'attempts' => env('YANDEX_DISK_RETRY_ATTEMPTS', 3),
        'base_delay' => env('YANDEX_DISK_RETRY_BASE_DELAY', 0.5),
        'max_delay' => env('YANDEX_DISK_RETRY_MAX_DELAY', 30),
    ],

    // Seconds to wait for one asynchronous operation (copying, moving or deleting a folder, emptying the Trash)
    // before OperationTimedOut.
    'operation_timeout' => env('YANDEX_DISK_OPERATION_TIMEOUT', 600),
];
