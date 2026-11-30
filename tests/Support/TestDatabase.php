<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Database\ConnectionFactory;

/**
 * Test database helper: a live MySQL/MariaDB connection plus a clean reload
 * of database/db.sql per test. Requires the credentials from the environment
 * (defaults match compose.yaml and a locally started MariaDB alike).
 */
final class TestDatabase
{
    public static function connect(): \PDO
    {
        return ConnectionFactory::fromEnv();
    }

    public static function connectAndLoadSchema(): \PDO
    {
        $pdo = self::connect();
        self::loadSchema($pdo);

        return $pdo;
    }

    public static function loadSchema(\PDO $pdo): void
    {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query(
            'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
        )->fetchAll(\PDO::FETCH_COLUMN) as $table) {
            $pdo->exec(sprintf('DROP TABLE IF EXISTS `%s`', $table));
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        foreach (self::statements((string) file_get_contents(__DIR__ . '/../../database/db.sql')) as $statement) {
            $pdo->exec($statement);
        }
    }

    /**
     * Split a plain schema file into executable statements. Safe here because
     * db.sql is DDL/DML only — no stored routines, no semicolons in strings.
     *
     * @return list<string>
     */
    private static function statements(string $sql): array
    {
        $withoutComments = implode(
            "\n",
            array_filter(
                explode("\n", $sql),
                static fn (string $line): bool => !str_starts_with(ltrim($line), '--'),
            ),
        );

        return array_values(array_filter(
            array_map('trim', explode(';', $withoutComments)),
            static fn (string $statement): bool => $statement !== '',
        ));
    }
}
