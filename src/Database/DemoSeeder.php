<?php

declare(strict_types=1);

namespace App\Database;

use RuntimeException;

/**
 * Loads the demo fixture set from database/seed/ into a freshly initialized
 * database.
 *
 * Idempotent by fixture identity: when the first fixture post is already
 * present the seeder exits without writing. A re-run therefore neither
 * duplicates rows nor resets operator moderation actions — moderation is a
 * soft status change and nothing in the demo ever hard-deletes rows, so a
 * seeded database stays recognizable forever.
 *
 * Product rules encoded here (ported from the 2012 MySQL triggers):
 * - usernames are stored lowercase (the lowercase triggers);
 * - allowlisted authors' posts are auto-approved (the whitelist bypass).
 */
final class DemoSeeder
{
    private const SEED_DIR = __DIR__ . '/../../database/seed';

    private const FIXTURE_FILE = 'demo.php';

    public function __construct(
        private readonly \PDO $pdo,
        private readonly string $seedDir = self::SEED_DIR,
    ) {
    }

    public function seed(): bool
    {
        $fixture = $this->loadFixture();

        if ($this->isSeeded($fixture)) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $authorIds = $this->seedAuthors($fixture['authors']);
            $this->seedUsernames('allowed_users', $fixture['allowedUsers']);
            $this->seedUsernames('blocked_users', $fixture['blockedUsers']);
            $this->seedUniqueValues('banned_words', 'word', $fixture['bannedWords']);
            $this->seedUniqueValues('keywords', 'phrase', $fixture['keywords']);
            $this->seedPosts($fixture['posts'], $fixture['allowedUsers'], $authorIds);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return true;
    }

    /**
     * @return array{authors: list<array{username: string, avatar: string}>, allowedUsers: list<string>, blockedUsers: list<string>, bannedWords: list<string>, keywords: list<string>, posts: list<array{author: string, body: string, image: string|null, engagement: int, status?: string}>}
     */
    private function loadFixture(): array
    {
        $file = $this->seedDir . '/' . self::FIXTURE_FILE;
        if (!is_file($file)) {
            throw new RuntimeException("Demo fixture not found: {$file}");
        }

        /** @var mixed $fixture */
        $fixture = require $file;
        if (!is_array($fixture)) {
            throw new RuntimeException('Demo fixture must return an array');
        }

        foreach (['authors', 'allowedUsers', 'blockedUsers', 'bannedWords', 'keywords', 'posts'] as $key) {
            if (!\array_key_exists($key, $fixture)) {
                throw new RuntimeException("Demo fixture is missing the '{$key}' section");
            }
        }

        return $fixture;
    }

    /**
     * @param array{posts: list<array{author: string, body: string, image: string|null, engagement: int, status?: string}>} $fixture
     */
    private function isSeeded(array $fixture): bool
    {
        $first = $fixture['posts'][0] ?? null;
        if ($first === null) {
            throw new RuntimeException('Demo fixture contains no posts');
        }

        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM posts WHERE body = ?');
        $statement->execute([$first['body']]);

        return (int) $statement->fetchColumn() > 0;
    }

    /**
     * @param list<array{username: string, avatar: string}> $authors
     *
     * @return array<string, int> lowercase username -> id
     */
    private function seedAuthors(array $authors): array
    {
        $insert = $this->pdo->prepare(
            'INSERT INTO authors (username, avatar_url) VALUES (?, ?)'
        );

        $ids = [];
        foreach ($authors as $author) {
            $username = mb_strtolower($author['username']);
            $insert->execute([$username, $author['avatar']]);
            $ids[$username] = (int) $this->pdo->lastInsertId();
        }

        return $ids;
    }

    /**
     * @param list<string> $usernames
     */
    private function seedUsernames(string $table, array $usernames): void
    {
        $insert = $this->pdo->prepare("INSERT INTO {$table} (username) VALUES (?)");
        foreach ($usernames as $username) {
            $insert->execute([mb_strtolower($username)]);
        }
    }

    /**
     * @param list<string> $values
     */
    private function seedUniqueValues(string $table, string $column, array $values): void
    {
        $insert = $this->pdo->prepare("INSERT INTO {$table} ({$column}) VALUES (?)");
        foreach ($values as $value) {
            $insert->execute([$value]);
        }
    }

    /**
     * @param list<array{author: string, body: string, image: string|null, engagement: int, status?: string}> $posts
     * @param list<string> $allowedUsers
     * @param array<string, int> $authorIds
     */
    private function seedPosts(array $posts, array $allowedUsers, array $authorIds): void
    {
        $allowed = array_map('mb_strtolower', $allowedUsers);
        $insert = $this->pdo->prepare(
            'INSERT INTO posts (author_id, body, image_url, engagement, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );

        $now = new \DateTimeImmutable();
        foreach ($posts as $index => $post) {
            $username = mb_strtolower($post['author']);
            if (!isset($authorIds[$username])) {
                throw new RuntimeException("Fixture post #{$index} references unknown author '{$post['author']}'");
            }

            // Allowlisted authors auto-approve — the whitelist bypass from the
            // legacy ingest path, applied at seed time.
            $status = \in_array($username, $allowed, true)
                ? 'approved'
                : ($post['status'] ?? 'pending');

            $createdAt = $now->modify(sprintf('-%d minutes', 5 * ($index + 1)))
                ->format('Y-m-d H:i:s');

            $insert->execute([
                $authorIds[$username],
                $post['body'],
                $post['image'],
                $post['engagement'],
                $status,
                $createdAt,
            ]);
        }
    }
}
