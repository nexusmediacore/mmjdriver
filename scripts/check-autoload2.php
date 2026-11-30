<?php

// Dump namespace mapping dari autoload_psr4.php
$map = include __DIR__.'/../vendor/composer/autoload_psr4.php';
foreach ($map as $ns => $paths) {
    echo $ns.' => '.(is_array($paths) ? implode(',', $paths) : $paths).PHP_EOL;
}
