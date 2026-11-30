<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the modernized schema (deliverable 2): MySQL 8 / InnoDB, real
 * foreign keys, the explicit status enum, and no triggers.
 */
final class SchemaTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = TestDatabase::connectAndLoadSchema();
    }

    public function testAllSevenTablesExist(): void
    {
        $tables = $this->tableNames();

        self::assertSame(
            ['allowed_users', 'authors', 'banned_words', 'blocked_users', 'keywords', 'posts', 'settings'],
            $tables,
        );
    }

    public function testAllTablesUseInnoDB(): void
    {
        $engines = $this->pdo->query(
            'SELECT table_name, engine FROM information_schema.tables
             WHERE table_schema = DATABASE()'
        )->fetchAll(\PDO::FETCH_KEY_PAIR);

        foreach ($this->tableNames() as $table) {
            self::assertSame('InnoDB', $engines[$table], "Table '{$table}' must be InnoDB");
        }
    }

    public function testPostsReferenceAuthorsViaForeignKey(): void
    {
        $fk = $this->pdo->query(
            "SELECT column_name, referenced_column_name
             FROM information_schema.key_column_usage
             WHERE table_schema = DATABASE()
               AND table_name = 'posts'
               AND constraint_name = 'fk_posts_author'
               AND referenced_table_name = 'authors'"
        )->fetch(\PDO::FETCH_ASSOC);

        self::assertNotFalse($fk, 'posts must declare a foreign key to authors');
        self::assertSame('author_id', $fk['column_name']);
        self::assertSame('id', $fk['referenced_column_name']);
    }

    public function testPostsStatusEnumHasTheThreeModerationStates(): void
    {
        $columnType = $this->pdo->query(
            "SELECT column_type FROM information_schema.columns
             WHERE table_schema = DATABASE()
               AND table_name = 'posts'
               AND column_name = 'status'"
        )->fetchColumn();

        self::assertSame("enum('pending','approved','removed')", strtolower((string) $columnType));
    }

    public function testShownAtIsNullable(): void
    {
        $isNullable = $this->pdo->query(
            "SELECT is_nullable FROM information_schema.columns
             WHERE table_schema = DATABASE()
               AND table_name = 'posts'
               AND column_name = 'shown_at'"
        )->fetchColumn();

        self::assertSame('YES', strtoupper((string) $isNullable));
    }

    public function testSchemaDeclaresNoTriggers(): void
    {
        $triggers = (int) $this->pdo->query(
            'SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()'
        )->fetchColumn();

        self::assertSame(0, $triggers, 'Trigger behaviors must live in application services');
    }

    public function testSettingsIsSeededWithASingleRow(): void
    {
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn());

        $row = $this->pdo->query(
            'SELECT auto_approve, show_wall, profanity_filter, question FROM settings LIMIT 1'
        )->fetch(\PDO::FETCH_ASSOC);

        self::assertSame('0', (string) $row['auto_approve']);
        self::assertSame('1', (string) $row['show_wall']);
        self::assertSame('1', (string) $row['profanity_filter']);
        self::assertNotFalse($row['question']);
    }

    public function testFixtureMediaDirectoriesExistUnderPublicAssets(): void
    {
        foreach (['public/assets/demo/avatars', 'public/assets/demo/images'] as $directory) {
            self::assertDirectoryExists($directory, "Missing demo asset directory: {$directory}");
            self::assertNotEmpty(
                glob($directory . '/*.png'),
                "Demo asset directory must ship local files: {$directory}",
            );
        }
    }

    /**
     * @return list<string>
     */
    private function tableNames(): array
    {
        /** @var list<string> */
        return $this->pdo->query(
            'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY table_name'
        )->fetchAll(\PDO::FETCH_COLUMN);
    }
}
