<?php

require __DIR__.'/../vendor/autoload.php';
// Autoload Minishlink namespace test
$loader = require __DIR__.'/../vendor/autoload.php';
var_dump(get_class($loader));
var_dump($loader->findFile('Minishlink\WebPush\VAPID'));
var_dump($loader->findFile('NotificationChannels\WebPush\WebPushChannel'));
