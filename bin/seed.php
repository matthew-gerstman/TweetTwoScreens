#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * CLI entry point for the demo seeder. Runs on app start (see compose.yaml);
 * idempotent, so every container restart is safe.
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Database\ConnectionFactory;
use App\Database\DemoSeeder;

$seeder = new DemoSeeder(ConnectionFactory::fromEnv());
fwrite(STDOUT, $seeder->seed()
    ? "Demo data seeded.\n"
    : "Demo data already seeded — skipping (operator actions preserved).\n");
