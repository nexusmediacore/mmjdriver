<?php

// Membuat keypair VAPID untuk Web Push. Jalankan sekali:
//   php scripts/generate-vapid.php
// lalu masukkan output ke .env (VAPID_PUBLIC_KEY / VAPID_PRIVATE_KEY).
require __DIR__.'/../vendor/autoload.php';

use Minishlink\WebPush\VAPID;

$keyset = VAPID::createVapidKeys();
echo 'VAPID_PUBLIC_KEY='.$keyset['publicKey'].PHP_EOL;
echo 'VAPID_PRIVATE_KEY='.$keyset['privateKey'].PHP_EOL;
echo 'VAPID_SUBJECT=mailto:admin@example.com'.PHP_EOL;
