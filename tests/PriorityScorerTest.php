<?php

declare(strict_types=1);

namespace App\Tests;

use App\Feed\PriorityScorer;
use App\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the priority scorer (deliverable 3): each boost rule and the
 * monotonic rescore that replaces the legacy `update_retweets` trigger.
 */
final class PriorityScorerTest extends TestCase
{
    private \PDO $pdo;

    private PriorityScorer $scorer;

    protected function setUp(): void
    {
        $this->pdo = TestDatabase::connectAndLoadSchema();
        $this->scorer = new PriorityScorer($this->pdo);
    }

    public function testBaseScoreIsTheEngagementValue(): void
    {
        self::assertSame(6, $this->scorer->score(5, hasImage: false, authorAllowed: false));
    }

    public function testImagePostsGetTheTimesTenBoost(): void
    {
        self::assertSame(
            $this->scorer->score(5, hasImage: false, authorAllowed: false) * 10,
            $this->scorer->score(5, hasImage: true, authorAllowed: false),
        );
    }

    public function testAllowlistedAuthorsGetTheThousandFoldBoost(): void
    {
        self::assertSame(
            $this->scorer->score(5, hasImage: false, authorAllowed: false) * 1000,
            $this->scorer->score(5, hasImage: false, authorAllowed: true),
        );
    }

    public function testBoostsStackForAnAllowlistedImagePost(): void
    {
        self::assertSame(60000, $this->scorer->score(5, hasImage: true, authorAllowed: true));
    }

    public function testZeroEngagementImagePostStillOutranksPlainZero(): void
    {
        // The legacy formula scored (count + 1) * 10 so an image post with no
        // engagement still surfaced above a bare one.
        self::assertGreaterThan(
            $this->scorer->score(0, hasImage: false, authorAllowed: false),
            $this->scorer->score(0, hasImage: true, authorAllowed: false),
        );
    }

    public function testRescoreNeverLowersTheStoredScore(): void
    {
        $postId = $this->createPost(engagement: 100);

        // A fresh engagement value that scores below the stored peak changes nothing.
        self::assertSame(100, $this->scorer->rescore($postId, newEngagement: 1));
        self::assertSame(100, $this->storedEngagement($postId));
    }

    public function testRescoreRaisesTheScoreWhenEngagementGrows(): void
    {
        $postId = $this->createPost(engagement: 100);

        self::assertSame(501, $this->scorer->rescore($postId, newEngagement: 500));
        self::assertSame(501, $this->storedEngagement($postId));
    }

    public function testRescoreAppliesTheBoosts(): void
    {
        $username = 'boosted_fan';
        $this->pdo->prepare('INSERT INTO allowed_users (username) VALUES (?)')
            ->execute([$username]);

        $postId = $this->createPost(engagement: 5, username: $username, imageUrl: '/assets/demo/images/x.jpg');

        // (5 + 1) x 10 (image) x 1000 (allowlisted).
        self::assertSame(60000, $this->scorer->rescore($postId, newEngagement: 5));
        self::assertSame(60000, $this->storedEngagement($postId));
    }

    public function testRescoreIsIdempotentForAnUnchangedPost(): void
    {
        $postId = $this->createPost(engagement: 42);

        $first = $this->scorer->rescore($postId, newEngagement: 7);
        $second = $this->scorer->rescore($postId, newEngagement: 7);

        self::assertSame($first, $second);
    }

    public function testRescoreReturnsNullForAMissingPost(): void
    {
        self::assertNull($this->scorer->rescore(9999, newEngagement: 10));
    }

    private function createAuthor(string $username): int
    {
        $insert = $this->pdo->prepare('INSERT INTO authors (username) VALUES (?)');
        $insert->execute([$username]);

        return (int) $this->pdo->lastInsertId();
    }

    private function createPost(int $engagement, string $username = 'poster', ?string $imageUrl = null): int
    {
        $authorId = $this->createAuthor($username);
        $insert = $this->pdo->prepare(
            'INSERT INTO posts (author_id, body, image_url, engagement, status)
             VALUES (?, ?, ?, ?, "approved")'
        );
        $insert->execute([$authorId, 'body', $imageUrl, $engagement]);

        return (int) $this->pdo->lastInsertId();
    }

    private function storedEngagement(int $postId): int
    {
        $statement = $this->pdo->prepare('SELECT engagement FROM posts WHERE id = ?');
        $statement->execute([$postId]);

        return (int) $statement->fetchColumn();
    }
}
