<?php

declare(strict_types=1);

use App\AppBuilder;

require __DIR__ . '/../vendor/autoload.php';

$app = AppBuilder::build();
$app->run();
