<?php

declare(strict_types=1);

namespace App\Database;

/**
 * Single source of truth for the PDO connection, shared by the HTTP app
 * (AppBuilder) and the CLI seeder (bin/seed.php). Credentials come from the
 * environment; the defaults match compose.yaml.
 */
final class ConnectionFactory
{
    public static function fromEnv(): \PDO
    {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $name = getenv('DB_NAME') ?: 'tweettwoscreens';
        $user = getenv('DB_USER') ?: 'tweettwoscreens';
        $pass = getenv('DB_PASS') ?: 'tweettwoscreens';

        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $name);

        return new \PDO($dsn, $user, $pass, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
}
