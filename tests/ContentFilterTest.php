<?php

declare(strict_types=1);

namespace App\Tests;

use App\Feed\ContentFilter;
use App\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the ingest gate (deliverable 3): banned words, leetspeak
 * variants, blocked authors, the allowlist bypass, username lowercasing,
 * and the auto-approve toggle.
 */
final class ContentFilterTest extends TestCase
{
    private \PDO $pdo;

    private ContentFilter $filter;

    protected function setUp(): void
    {
        $this->pdo = TestDatabase::connectAndLoadSchema();
        $this->filter = new ContentFilter($this->pdo);
        $this->banWord('heck');
    }

    public function testRejectsPostsWithBannedWordsCaseInsensitively(): void
    {
        $decision = $this->filter->decide('anonymous', 'What the HECK is this schedule');

        self::assertFalse($decision->accepted);
        self::assertSame('banned_word:heck', $decision->reason);
    }

    public function testRejectsLeetspeakVariantsOfBannedWords(): void
    {
        $decision = $this->filter->decide('anonymous', 'oh h3ck, the wifi is down');

        self::assertFalse($decision->accepted);
        self::assertSame('banned_word:heck', $decision->reason);
    }

    public function testRejectedPostsWriteNothing(): void
    {
        $this->filter->ingest('anonymous', 'what the heck', engagement: 50);

        self::assertSame(0, $this->postCount(), 'A rejected post must leave no row behind');
    }

    public function testRejectsBlockedAuthors(): void
    {
        $this->blockUser('dementor_dan');

        $decision = $this->filter->decide('Dementor_Dan', 'a perfectly friendly message');

        self::assertFalse($decision->accepted);
        self::assertSame('blocked_author', $decision->reason);
    }

    public function testBlockWinsWhenAnAuthorIsBothAllowedAndBlocked(): void
    {
        $this->allowUser('recently_rusty');
        $this->blockUser('recently_rusty');

        $decision = $this->filter->decide('recently_rusty', 'still friendly');

        self::assertFalse($decision->accepted);
    }

    public function testAllowlistedAuthorsBypassTheWordFilterAndModeration(): void
    {
        $this->allowUser('mattgerstman');

        $decision = $this->filter->decide('mattgerstman', 'heck of a show tonight!');

        self::assertTrue($decision->accepted);
        self::assertSame('approved', $decision->status);

        $postId = $this->filter->ingest('mattgerstman', 'heck of a show tonight!');
        self::assertNotNull($postId);

        $statement = $this->pdo->prepare('SELECT status FROM posts WHERE id = ?');
        $statement->execute([$postId]);
        self::assertSame('approved', $statement->fetchColumn());
    }

    public function testRegularPostsLandPending(): void
    {
        $decision = $this->filter->decide('quidditch_fan', 'Go team!');

        self::assertTrue($decision->accepted);
        self::assertSame('pending', $decision->status);
    }

    public function testAutoApproveSettingAdmitsPostsApproved(): void
    {
        $this->pdo->exec('UPDATE settings SET auto_approve = 1');

        $decision = $this->filter->decide('quidditch_fan', 'Go team!');

        self::assertTrue($decision->accepted);
        self::assertSame('approved', $decision->status);
        self::assertSame('auto_approve', $decision->reason);
    }

    public function testIngestStoresUsernamesLowercase(): void
    {
        $postId = $this->filter->ingest('MixedCase_Fan', 'Hello from the audience!');

        self::assertNotNull($postId);

        $statement = $this->pdo->prepare(
            'SELECT a.username FROM posts p JOIN authors a ON a.id = p.author_id WHERE p.id = ?'
        );
        $statement->execute([$postId]);

        self::assertSame('mixedcase_fan', $statement->fetchColumn());
    }

    public function testIngestReusesTheExistingAuthorRow(): void
    {
        $this->createAuthor('existing_fan');
        $this->filter->ingest('EXISTING_FAN', 'Hello again!');

        self::assertSame(1, $this->authorCount('existing_fan'), 'Ingest must not duplicate author rows');
    }

    private function banWord(string $word): void
    {
        $this->pdo->prepare('INSERT INTO banned_words (word) VALUES (?)')->execute([$word]);
    }

    private function allowUser(string $username): void
    {
        $this->pdo->prepare('INSERT INTO allowed_users (username) VALUES (?)')->execute([$username]);
    }

    private function blockUser(string $username): void
    {
        $this->pdo->prepare('INSERT INTO blocked_users (username) VALUES (?)')->execute([$username]);
    }

    private function createAuthor(string $username): void
    {
        $this->pdo->prepare('INSERT INTO authors (username) VALUES (?)')->execute([$username]);
    }

    private function postCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn();
    }

    private function authorCount(string $username): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM authors WHERE username = ?');
        $statement->execute([$username]);

        return (int) $statement->fetchColumn();
    }
}
