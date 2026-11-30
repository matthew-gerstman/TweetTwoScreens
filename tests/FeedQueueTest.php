<?php

declare(strict_types=1);

namespace App\Tests;

use App\Feed\FeedQueue;
use App\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the feed queue (deliverable 3): score ordering, mark-shown,
 * recycle-when-empty, and that removed/pending posts never reach the wall.
 */
final class FeedQueueTest extends TestCase
{
    private \PDO $pdo;

    private FeedQueue $queue;

    protected function setUp(): void
    {
        $this->pdo = TestDatabase::connectAndLoadSchema();
        $this->queue = new FeedQueue($this->pdo);
    }

    public function testServesApprovedPostsOrderedByScoreHighestFirst(): void
    {
        $this->createPost('low', engagement: 10);
        $this->createPost('high', engagement: 30);
        $this->createPost('middle', engagement: 20);

        $batch = $this->queue->take(2);

        self::assertSame(
            ['high', 'middle'],
            array_column($batch, 'username'),
        );
    }

    public function testBreaksScoreTiesDeterministicallyByInsertionOrder(): void
    {
        $this->createPost('first', engagement: 50);
        $this->createPost('second', engagement: 50);

        $batch = $this->queue->take(2);

        self::assertSame(['first', 'second'], array_column($batch, 'username'));
    }

    public function testServingStampsShownAt(): void
    {
        $id = $this->createPost('stamped', engagement: 5);

        $this->queue->take(1);

        $statement = $this->pdo->prepare('SELECT shown_at FROM posts WHERE id = ?');
        $statement->execute([$id]);

        self::assertNotNull($statement->fetchColumn(), 'A served post must be marked shown');
    }

    public function testShownPostsDoNotRepeatWhileFreshPostsRemain(): void
    {
        $this->createPost('a', engagement: 30);
        $this->createPost('b', engagement: 20);
        $this->createPost('c', engagement: 10);

        $first = $this->queue->take(1);
        $second = $this->queue->take(1);

        self::assertSame('a', array_column($first, 'username')[0]);
        self::assertSame('b', $second[0]['username'], 'Fresh stock must be served before anything repeats');
        self::assertCount(1, $second);
    }

    public function testRecyclesShownPostsWhenTheFreshQueueIsEmpty(): void
    {
        $firstId = $this->createPost('lonely', engagement: 10);

        $firstBatch = $this->queue->take(5);
        $secondBatch = $this->queue->take(5);

        self::assertNotSame([], $firstBatch);
        self::assertSame(
            array_column($firstBatch, 'id'),
            array_column($secondBatch, 'id'),
            'An empty fresh queue must recycle shown posts rather than starve',
        );
        self::assertSame((string) $firstId, (string) $secondBatch[0]['id']);
    }

    public function testRecyclingPrefersTheLeastRecentlyShownPost(): void
    {
        $first = $this->createPost('shown_first', engagement: 10);
        $second = $this->createPost('shown_second', engagement: 10);

        $this->queue->take(2); // both shown, first listed first

        // Pretend a moment passed between the two shows.
        $this->pdo->prepare('UPDATE posts SET shown_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = ?')
            ->execute([$first]);

        $recycled = $this->queue->take(2);

        self::assertSame(
            [(string) $first, (string) $second],
            array_map('strval', array_column($recycled, 'id')),
            'Recycling must start from the least recently shown post',
        );
    }

    public function testRemovedPostsAreNeverServedOrRecycled(): void
    {
        $removedId = $this->createPost('cancelled', engagement: 999, status: 'removed');
        $this->createPost('good', engagement: 5);

        $freshBatch = $this->queue->take(10);
        $recycledBatch = $this->queue->take(10);

        self::assertNotContains((string) $removedId, array_map('strval', array_column($freshBatch, 'id')));
        self::assertNotContains((string) $removedId, array_map('strval', array_column($recycledBatch, 'id')));
    }

    public function testPendingPostsAreNeverServed(): void
    {
        $this->createPost('awaiting_review', engagement: 999, status: 'pending');

        self::assertSame([], $this->queue->take(10));
    }

    public function testEmptyDatabaseYieldsAnEmptyBatch(): void
    {
        self::assertSame([], $this->queue->take(5));
    }

    private function createPost(string $username, int $engagement, string $status = 'approved'): int
    {
        $author = $this->pdo->prepare('INSERT INTO authors (username) VALUES (?)');
        $author->execute([$username]);

        $post = $this->pdo->prepare(
            'INSERT INTO posts (author_id, body, engagement, status) VALUES (?, ?, ?, ?)'
        );
        $post->execute([(int) $this->pdo->lastInsertId(), 'body of ' . $username, $engagement, $status]);

        return (int) $this->pdo->lastInsertId();
    }
}
