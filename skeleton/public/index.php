<?php

declare(strict_types=1);

use Renesans\Application\HttpKernel;

$app = require dirname(__DIR__) . '/bootstrap.php';
$kernel = new HttpKernel($app);

$kernel->run();
