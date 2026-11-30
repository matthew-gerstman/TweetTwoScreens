<?php

declare(strict_types=1);

namespace App\Tests;

use App\Database\DemoSeeder;
use App\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the demo seeder (deliverable 2): expected fixture counts,
 * allowlist auto-approval, offline-only media, and idempotency — a second
 * run changes nothing and preserves operator moderation actions.
 */
final class DemoSeederTest extends TestCase
{
    private const WALL_BATCH_SIZE = 10;

    private \PDO $pdo;

    private DemoSeeder $seeder;

    protected function setUp(): void
    {
        $this->pdo = TestDatabase::connectAndLoadSchema();
        $this->seeder = new DemoSeeder($this->pdo);
    }

    public function testSeedsTheExpectedFixtureCounts(): void
    {
        $this->seeder->seed();

        self::assertSame(9, $this->tableCount('authors'), 'authors');
        self::assertSame(28, $this->tableCount('posts'), 'posts');
        self::assertSame(3, $this->tableCount('allowed_users'), 'allowed_users');
        self::assertSame(1, $this->tableCount('blocked_users'), 'blocked_users');
        self::assertSame(4, $this->tableCount('banned_words'), 'banned_words');
        self::assertSame(3, $this->tableCount('keywords'), 'keywords');
        self::assertSame(1, $this->tableCount('settings'), 'settings');
    }

    public function testAllowlistedAuthorsPostsAreAutoApproved(): void
    {
        $this->seeder->seed();

        $rows = $this->pdo->query(
            "SELECT p.status, COUNT(*) AS n
             FROM posts p
             JOIN authors a ON a.id = p.author_id
             JOIN allowed_users w ON w.username = a.username
             GROUP BY p.status"
        )->fetchAll(\PDO::FETCH_KEY_PAIR);

        self::assertSame(
            ['approved' => 6],
            array_map('intval', $rows),
            'Allowlisted authors must seed as approved and nothing else',
        );
    }

    public function testBannedWordPostsArePendingSoTheyCanNeverReachTheWall(): void
    {
        $this->seeder->seed();

        $statuses = $this->pdo->query(
            "SELECT DISTINCT p.status
             FROM posts p
             JOIN banned_words b
               ON LOWER(p.body) LIKE CONCAT('%', b.word, '%')"
        )->fetchAll(\PDO::FETCH_COLUMN);

        self::assertSame(['pending'], $statuses);
    }

    public function testFixtureContainsTheLeetspeakBannedWordPost(): void
    {
        $this->seeder->seed();

        $hits = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM posts WHERE LOWER(body) LIKE '%h3ck%'"
        )->fetchColumn();

        self::assertGreaterThanOrEqual(1, $hits, "The leetspeak variant 'h3ck' must appear in a fixture post");
    }

    public function testSeedsMoreApprovedPostsThanOneWallBatch(): void
    {
        $this->seeder->seed();

        $approved = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM posts WHERE status = 'approved'"
        )->fetchColumn();

        self::assertGreaterThan(self::WALL_BATCH_SIZE, $approved);
    }

    public function testFixtureIncludesEngagementTiesAmongApprovedPosts(): void
    {
        $this->seeder->seed();

        $tiedScores = $this->pdo->query(
            "SELECT engagement, COUNT(*) AS n
             FROM posts
             WHERE status = 'approved'
             GROUP BY engagement
             HAVING COUNT(*) > 1"
        )->fetchAll(\PDO::FETCH_KEY_PAIR);

        self::assertNotEmpty($tiedScores, 'Fixture must include engagement ties');
        self::assertSame(2, count($tiedScores), 'Exactly two tie pairs are specified');
    }

    public function testAllFixtureMediaAreLocalFilesUnderPublicAssetsDemo(): void
    {
        $this->seeder->seed();

        $paths = array_merge(
            $this->pdo->query('SELECT avatar_url FROM authors')->fetchAll(\PDO::FETCH_COLUMN),
            $this->pdo->query(
                "SELECT image_url FROM posts WHERE image_url IS NOT NULL"
            )->fetchAll(\PDO::FETCH_COLUMN),
        );

        self::assertNotEmpty($paths, 'Fixture must include avatars and images');
        foreach ($paths as $path) {
            self::assertStringStartsWith('/assets/demo/', $path, "Media URL must be local: {$path}");

            $file = __DIR__ . '/../public' . $path;
            self::assertFileExists($file, "Referenced demo asset is missing from the repo: {$path}");
        }
    }

    public function testSecondRunChangesNothingAndPreservesOperatorActions(): void
    {
        $this->seeder->seed();

        // Simulate operator moderation: remove a post and edit the question.
        $maxId = (int) $this->pdo->query('SELECT MAX(id) FROM posts')->fetchColumn();
        $this->pdo->exec("UPDATE posts SET status = 'removed' WHERE id = {$maxId}");
        $this->pdo->exec("UPDATE settings SET question = 'Edited by the operator'");

        $before = $this->snapshot();
        $this->seeder->seed();
        self::assertSame($before, $this->snapshot(), 'Second seeder run must change nothing');

        // The moderation actions survive the re-run.
        self::assertSame(
            'removed',
            $this->pdo->query("SELECT status FROM posts WHERE id = {$maxId}")->fetchColumn(),
            'Operator removal must not be reset by a re-seed',
        );
        self::assertSame(
            'Edited by the operator',
            $this->pdo->query('SELECT question FROM settings')->fetchColumn(),
            'Operator question edit must not be reset by a re-seed',
        );
    }

    public function testUsernamesAreStoredLowercase(): void
    {
        $this->seeder->seed();

        $nonLowercase = (int) $this->pdo->query(
            'SELECT COUNT(*) FROM authors WHERE username != LOWER(username)'
        )->fetchColumn();

        self::assertSame(0, $nonLowercase, 'Ingest lowercasing replaces the legacy MySQL triggers');
    }

    /**
     * Full content of every table, ordered — the idempotency baseline.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['authors', 'posts', 'allowed_users', 'blocked_users', 'banned_words', 'keywords', 'settings'] as $table) {
            $snapshot[$table] = $this->pdo->query("SELECT * FROM {$table} ORDER BY 1")->fetchAll(\PDO::FETCH_ASSOC);
        }

        return $snapshot;
    }

    private function tableCount(string $table): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }
}
