<?php

declare(strict_types=1);

$package = dirname(__DIR__);
$loader = require $package . '/vendor/autoload.php';
$loader->setPsr4('Componenta\\Policy\\', $package . '/src');
$loader->setPsr4('Componenta\\Policy\\Tests\\', __DIR__);
