<?php

declare(strict_types=1);

namespace App\Tests;

use App\AppBuilder;
use App\Feed\ContentFilter;
use App\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * Verifies the operator panel's HTTP surface (deliverable 5) — each action's
 * database effect:
 *
 *  - approve moves pending → approved;
 *  - push makes an already-shown approved post eligible again (shown_at
 *    cleared) — eligibility stamped per the status model;
 *  - remove flips status to removed and never deletes the row;
 *  - blocking an author adds the blocklist row AND removes their existing
 *    posts (the in-app `blacklist_tweets` cascade);
 *  - allowing an author adds the allowlist row and their future posts skip
 *    pending;
 *  - keyword / banned-word editors add and remove rows;
 *  - the question editor and the auto-approve / show-wall toggles persist
 *    to settings;
 *  - the panel page carries the visible local-only note.
 */
final class MonitorEndpointTest extends TestCase
{
    private \PDO $pdo;

    private App $app;

    protected function setUp(): void
    {
        $this->pdo = TestDatabase::connectAndLoadSchema();
        $this->app = AppBuilder::build();
    }

    public function testMonitorPageCarriesTheLocalOnlyNoteAndBothPanes(): void
    {
        $response = $this->get('/monitor');

        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Never expose it beyond localhost', $html, 'The unauthenticated panel must warn visibly.');
        self::assertStringContainsString('id="pending_tweets"', $html);
        self::assertStringContainsString('id="approved_tweets"', $html);
    }

    public function testStateEndpointListsPendingAndApprovedAndSkipsRemoved(): void
    {
        $this->seedAuthor('wait');
        $this->seedAuthor('ready');
        $this->seedAuthor('gone');
        $this->seedPost('wait', engagement: 10, status: 'pending');
        $this->seedPost('ready', engagement: 20, status: 'approved');
        $this->seedPost('gone', engagement: 30, status: 'removed');

        $state = $this->state();

        self::assertSame(
            ['pending', 'approved', 'settings', 'keywords', 'bannedWords', 'allowedUsers', 'blockedUsers'],
            array_keys($state),
        );
        self::assertSame(['wait'], array_column($state['pending'], 'author'));
        self::assertSame(['ready'], array_column($state['approved'], 'author'), 'Removed and pending posts must not reach the approved pane');

        $row = $state['approved'][0];
        self::assertSame(
            ['id', 'author', 'avatar', 'body', 'image', 'engagement', 'createdAt', 'status', 'shownAt'],
            array_keys($row),
            'Board rows extend the one post contract with status and shownAt',
        );
        self::assertNull($row['shownAt']);
    }

    public function testApproveMovesPendingToApproved(): void
    {
        $this->seedAuthor('wait');
        $id = $this->seedPost('wait', engagement: 10, status: 'pending');

        $response = $this->postJson('/monitor/approve', ['id' => $id]);

        self::assertSame(200, $response['status']);
        self::assertTrue($response['payload']['ok']);
        self::assertSame('approved', $this->postStatus($id));
    }

    public function testApproveAnswers409ForNonPendingAnd404ForMissing(): void
    {
        $this->seedAuthor('ready');
        $approvedId = $this->seedPost('ready', engagement: 10, status: 'approved');

        $conflict = $this->postJson('/monitor/approve', ['id' => $approvedId]);
        self::assertSame(409, $conflict['status']);
        self::assertSame('approved', $this->postStatus($approvedId), 'An invalid transition must not change the status');

        $missing = $this->postJson('/monitor/approve', ['id' => 999999]);
        self::assertSame(404, $missing['status']);
    }

    public function testPushClearsShownAtSoAnApprovedPostBecomesEligibleAgain(): void
    {
        $this->seedAuthor('ready');
        $id = $this->seedPost('ready', engagement: 10, status: 'approved');
        $this->pdo->exec("UPDATE posts SET shown_at = '2026-11-30 10:00:00' WHERE id = {$id}");

        $response = $this->postJson('/monitor/push', ['id' => $id]);

        self::assertSame(200, $response['status']);
        $row = $this->pdo->query("SELECT status, shown_at FROM posts WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('approved', $row['status']);
        self::assertNull($row['shown_at'], 'Push must stamp eligibility by clearing shown_at');
    }

    public function testPushRefusesPendingPosts(): void
    {
        $this->seedAuthor('wait');
        $id = $this->seedPost('wait', engagement: 10, status: 'pending');

        $response = $this->postJson('/monitor/push', ['id' => $id]);

        self::assertSame(409, $response['status']);
        self::assertSame('pending', $this->postStatus($id));
    }

    public function testRemoveSoftDeletesWithoutTouchingOtherRows(): void
    {
        $this->seedAuthor('doomed');
        $this->seedAuthor('innocent');
        $id = $this->seedPost('doomed', engagement: 10, status: 'approved');
        $otherId = $this->seedPost('innocent', engagement: 20, status: 'approved');

        $response = $this->postJson('/monitor/remove', ['id' => $id]);

        self::assertSame(200, $response['status']);

        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM posts")->fetchColumn();
        self::assertSame(2, $count, 'Removal is soft — no SQL DELETE');

        $row = $this->pdo->query("SELECT status FROM posts WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('removed', $row['status']);
        self::assertSame('approved', $this->postStatus($otherId), 'Removal must not cascade to other authors');

        // Removed posts vanish from the board but survive as rows.
        $state = $this->state();
        self::assertSame(['innocent'], array_column($state['approved'], 'author'), 'The removed post must leave the board');
        self::assertNotContains('doomed', array_column($state['pending'], 'author'));
    }

    public function testBlockAddsRowAndRemovesTheAuthorsExistingPosts(): void
    {
        $this->seedAuthor('pest');
        $pendingId = $this->seedPost('pest', engagement: 10, status: 'pending');
        $approvedId = $this->seedPost('pest', engagement: 20, status: 'approved');

        // Mixed case on purpose: blocklists store lowercase (legacy trigger).
        $response = $this->postJson('/monitor/block', ['username' => 'Pest']);

        self::assertSame(200, $response['status']);
        self::assertSame(1, $this->countRows('blocked_users', 'pest'), 'The blocklist row must exist');
        self::assertSame('removed', $this->postStatus($pendingId), "Blocking must remove the author's existing posts");
        self::assertSame('removed', $this->postStatus($approvedId));
        self::assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn(), 'The cascade is soft removal, not deletion');

        // The gate also applies to future posts: a blocked author is rejected at ingest.
        $decision = (new ContentFilter($this->pdo))->decide('pest', 'one more for the wall');
        self::assertFalse($decision->accepted);
    }

    public function testAllowAddsRowAndAutoApprovesFuturePosts(): void
    {
        $response = $this->postJson('/monitor/allow', ['username' => 'TrustedFan']);

        self::assertSame(200, $response['status']);
        self::assertSame(1, $this->countRows('allowed_users', 'trustedfan'), 'Usernames store lowercase');

        // A repeat allow must not duplicate the row.
        $this->postJson('/monitor/allow', ['username' => 'trustedfan']);
        self::assertSame(1, $this->countRows('allowed_users', 'trustedfan'));

        // Future posts skip pending entirely (the allowlist bypass).
        $filter = new ContentFilter($this->pdo);
        $postId = $filter->ingest('trustedfan', 'straight onto the wall');
        self::assertNotNull($postId);
        self::assertSame('approved', $this->postStatus($postId));
    }

    public function testAllowRemoveDropsTheRowOnly(): void
    {
        $this->seedAuthor('trusted');
        $this->postJson('/monitor/allow', ['username' => 'trusted']);

        $response = $this->postJson('/monitor/allow/remove', ['username' => 'trusted']);

        self::assertSame(200, $response['status']);
        self::assertSame(0, $this->countRows('allowed_users', 'trusted'));
    }

    public function testBlockRemoveDropsTheRowButNotTheRemovedPosts(): void
    {
        $this->seedAuthor('pest');
        $id = $this->seedPost('pest', engagement: 10, status: 'pending');
        $this->postJson('/monitor/block', ['username' => 'pest']);

        $response = $this->postJson('/monitor/block/remove', ['username' => 'pest']);

        self::assertSame(200, $response['status']);
        self::assertSame(0, $this->countRows('blocked_users', 'pest'));
        self::assertSame('removed', $this->postStatus($id), 'Lifting a block is not an un-delete');
    }

    public function testKeywordEditorAddsAndRemoves(): void
    {
        $added = $this->postJson('/monitor/keywords/add', ['phrase' => 'Physics is fun']);
        self::assertSame(200, $added['status']);
        self::assertSame(1, $this->countRows('keywords', 'Physics is fun'));

        // Duplicate add changes nothing (single unique row).
        $this->postJson('/monitor/keywords/add', ['phrase' => 'Physics is fun']);
        self::assertSame(1, $this->countRows('keywords', 'Physics is fun'));

        $removed = $this->postJson('/monitor/keywords/remove', ['phrase' => 'Physics is fun']);
        self::assertSame(200, $removed['status']);
        self::assertSame(0, $this->countRows('keywords', 'Physics is fun'));
        self::assertSame([], $this->state()['keywords'], 'The board reflects the edit immediately');
    }

    public function testBannedWordEditorAddsAndRemoves(): void
    {
        $added = $this->postJson('/monitor/banned-words/add', ['word' => 'globber']);
        self::assertSame(200, $added['status']);
        self::assertSame(1, $this->countRows('banned_words', 'globber'));

        $removed = $this->postJson('/monitor/banned-words/remove', ['word' => 'globber']);
        self::assertSame(200, $removed['status']);
        self::assertSame(0, $this->countRows('banned_words', 'globber'));
    }

    public function testBannedWordEditorStopsLeetspeakAtIngest(): void
    {
        $this->postJson('/monitor/banned-words/add', ['word' => 'heck']);

        $decision = (new ContentFilter($this->pdo))->decide('someone', 'what the h3ck');
        self::assertFalse($decision->accepted, 'A banned word must catch its leetspeak variant');
    }

    public function testQuestionEditorPersists(): void
    {
        $response = $this->postJson('/monitor/question', ['question' => 'Who wins the house cup?']);

        self::assertSame(200, $response['status']);
        $row = $this->pdo->query('SELECT question FROM settings LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('Who wins the house cup?', $row['question']);
    }

    public function testTogglesPersistToSettings(): void
    {
        $response = $this->postJson('/monitor/toggles', ['autoApprove' => true, 'showWall' => false]);

        self::assertSame(200, $response['status']);
        $row = $this->pdo->query('SELECT auto_approve, show_wall FROM settings LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(1, (int) $row['auto_approve']);
        self::assertSame(0, (int) $row['show_wall']);
        self::assertFalse($this->state()['settings']['showWall'], 'The board reflects the toggle');
    }

    public function testShowWallOffEmptiesTheFeed(): void
    {
        $this->seedAuthor('ready');
        $this->seedPost('ready', engagement: 10, status: 'approved');
        $this->postJson('/monitor/toggles', ['showWall' => false]);

        $response = $this->postJson('/feed', []);

        self::assertSame(200, $response['status']);
        self::assertSame([], $response['payload']['posts'], 'The show-wall toggle gates the feed');
    }

    public function testInvalidInputAnswers400(): void
    {
        self::assertSame(400, $this->postJson('/monitor/approve', [])['status']);
        self::assertSame(400, $this->postJson('/monitor/allow', ['username' => ''])['status']);
        self::assertSame(400, $this->postJson('/monitor/toggles', [])['status']);
    }

    // -- helpers ------------------------------------------------------------

    /**
     * @return array{status: int, payload: array<string, mixed>}
     */
    private function postJson(string $path, array $payload): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', $path)
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode($payload, JSON_THROW_ON_ERROR)));

        $response = $this->app->handle($request);

        return [
            'status' => $response->getStatusCode(),
            'payload' => json_decode((string) $response->getBody(), true, JSON_THROW_ON_ERROR)
                ?? [],
        ];
    }

    private function get(string $path): \Psr\Http\Message\ResponseInterface
    {
        return $this->app->handle((new ServerRequestFactory())->createServerRequest('GET', $path));
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $response = $this->get('/monitor/state');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));

        return json_decode((string) $response->getBody(), true, JSON_THROW_ON_ERROR);
    }

    private function postStatus(int $postId): string
    {
        $statement = $this->pdo->prepare('SELECT status FROM posts WHERE id = ?');
        $statement->execute([$postId]);
        $status = $statement->fetchColumn();

        self::assertNotFalse($status, "Post {$postId} must still exist");

        return (string) $status;
    }

    private function countRows(string $table, string $value): int
    {
        $column = ['allowed_users' => 'username', 'blocked_users' => 'username', 'keywords' => 'phrase', 'banned_words' => 'word'][$table];
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE {$column} = ?");
        $statement->execute([$value]);

        return (int) $statement->fetchColumn();
    }

    private function seedAuthor(string $username): int
    {
        $statement = $this->pdo->prepare('INSERT INTO authors (username, avatar_url) VALUES (?, NULL)');
        $statement->execute([$username]);

        return (int) $this->pdo->lastInsertId();
    }

    private function seedPost(string $author, int $engagement, string $status = 'approved'): int
    {
        $select = $this->pdo->prepare('SELECT id FROM authors WHERE username = ?');
        $select->execute([$author]);
        $authorId = (int) $select->fetchColumn();

        $statement = $this->pdo->prepare(
            'INSERT INTO posts (author_id, body, image_url, engagement, status) VALUES (?, ?, NULL, ?, ?)'
        );
        $statement->execute([$authorId, 'body of ' . $author, $engagement, $status]);

        return (int) $this->pdo->lastInsertId();
    }
}
