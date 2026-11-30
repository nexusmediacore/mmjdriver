<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Web Push (VAPID)
    |--------------------------------------------------------------------------
    |
    | Kredensial VAPID untuk Web Push API native browser (Chrome, Edge,
    | Firefox, dll). Kunci dibuat dengan:
    |   php artisan webpush:generate (lihat scripts/generate-vapid.php)
    | Simpan private key di .env — JANGAN di frontend.
    |
    */

    'vapid' => [
        'subject' => env('VAPID_SUBJECT', 'mailto:admin@example.com'),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
    ],

    'ttl' => env('WEBPUSH_TTL', 3600),

    'minishlink_web_push' => [
        // Opsi tambahan Minishlink\WebPush (ba8/urgency dsb).
        'automatic_padding' => true,
    ],

    'enabled' => env('WEBPUSH_ENABLED', true),
];
