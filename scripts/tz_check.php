<?php

use Illuminate\Contracts\Console\Kernel;

// Debug timezone (dijalankan: php scripts/tz_check.php setelah composer dump-autoload / artisan serve)
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

echo 'app.timezone          = '.config('app.timezone')."\n";
echo 'app.timezone_display  = '.(config('app.timezone_display') ?? '(null)')."\n";
echo 'now()                 = '.now()->format('Y-m-d H:i:s')."\n";
echo 'now(Asia/Jakarta)     = '.now('Asia/Jakarta')->format('Y-m-d H:i:s')."\n";
echo 'PHP ini date.timezone = '.ini_get('date.timezone')."\n";
