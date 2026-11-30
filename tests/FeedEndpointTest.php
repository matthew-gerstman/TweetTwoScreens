<?php

declare(strict_types=1);

namespace App\Tests;

use App\AppBuilder;
use App\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Verifies the public wall's HTTP surface (deliverable 4):
 *
 *  - POST /feed emits the one contract shape ({posts:[{id, author, avatar,
 *    body, image, engagement, createdAt}]}) — image always present, null
 *    when none — the same shape the wall page's first paint carries;
 *  - batches are ordered by score, highest first;
 *  - posts do not repeat while fresh stock remains;
 *  - removed posts never appear, even through recycling;
 *  - GET /question returns the current settings.question.
 */
final class FeedEndpointTest extends TestCase
{
    private \PDO $pdo;

    private App $app;

    protected function setUp(): void
    {
        $this->pdo = TestDatabase::connectAndLoadSchema();
        $this->app = AppBuilder::build();
    }

    public function testFeedMatchesTheContractShape(): void
    {
        $this->seedAuthor('gamer', avatar: '/assets/demo/avatars/quidditch_fan.png');
        $this->seedPost('gamer', engagement: 120, image: '/assets/demo/images/dance_floor.png');
        $this->seedAuthor('plain');
        $this->seedPost('plain', engagement: 50, image: null);

        $posts = $this->feedPosts();

        self::assertCount(2, $posts);
        foreach ($posts as $post) {
            self::assertSame(
                ['id', 'author', 'avatar', 'body', 'image', 'engagement', 'createdAt'],
                array_keys($post),
                'Every post must carry exactly the contract keys — one shape everywhere',
            );
            self::assertArrayHasKey('image', $post, 'The image key is always present');
        }

        $withImage = $posts[0];
        self::assertSame('/assets/demo/images/dance_floor.png', $withImage['image']);
        self::assertSame('/assets/demo/avatars/quidditch_fan.png', $withImage['avatar']);
        self::assertSame('gamer', $withImage['author']);
        self::assertSame(120, $withImage['engagement']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $withImage['createdAt']);

        $withoutImage = $posts[1];
        self::assertNull(
            $withoutImage['image'],
            'A post without an image must carry image: null, not omit the key',
        );
    }

    public function testFeedOrdersByScoreHighestFirst(): void
    {
        foreach (['low' => 10, 'high' => 30, 'middle' => 20] as $author => $engagement) {
            $this->seedAuthor($author);
            $this->seedPost($author, engagement: $engagement);
        }

        $authors = array_column($this->feedPosts(), 'author');

        self::assertSame(['high', 'middle', 'low'], $authors);
    }

    public function testFeedDoesNotRepeatPostsWhileFreshStockRemains(): void
    {
        for ($i = 1; $i <= 8; $i++) {
            $this->seedAuthor("author_{$i}");
            $this->seedPost("author_{$i}", engagement: $i * 10);
        }

        $first = $this->feedPosts();
        $second = $this->feedPosts();

        self::assertCount(5, $first);
        self::assertCount(3, $second, 'The fresh stock (8 posts) must cover both batches without repeats');
        self::assertEmpty(
            array_intersect(array_column($first, 'id'), array_column($second, 'id')),
            'No post may repeat while fresh stock remains',
        );
    }

    public function testRemovedPostsNeverAppearEvenThroughRecycling(): void
    {
        $this->seedAuthor('doomed');
        $this->seedPost('doomed', engagement: 999, status: 'removed');
        $this->seedAuthor('good');
        $this->seedPost('good', engagement: 5);

        $fresh = $this->feedPosts(count: 10);
        $recycled = $this->feedPosts(count: 10);

        self::assertSame(['good'], array_column($fresh, 'author'));
        self::assertSame(
            ['good'],
            array_column($recycled, 'author'),
            'A removed post must be excluded from the recycle path too',
        );
    }

    public function testWallPageEmbedsTheFirstBatchInTheContractShape(): void
    {
        $this->seedAuthor('panel');
        $this->seedPost('panel', engagement: 42);
        $this->pdo->exec("UPDATE settings SET question = 'What is the wall showing?'");

        $response = $this->handle('GET', '/');
        self::assertSame(200, $response->getStatusCode());

        $html = (string) $response->getBody();
        self::assertSame(1, preg_match('/<script id="initial-posts" type="application\/json">(.*?)<\/script>/s', $html, $matches));
        $embedded = json_decode($matches[1], true, JSON_THROW_ON_ERROR);

        self::assertIsArray($embedded);
        self::assertNotEmpty($embedded, 'The wall page must carry its first batch');
        foreach ($embedded as $post) {
            self::assertSame(
                ['id', 'author', 'avatar', 'body', 'image', 'engagement', 'createdAt'],
                array_keys($post),
                'The server-rendered first paint must use the same contract as POST /feed',
            );
        }

        self::assertSame(
            array_column($this->feedPosts(), 'id'),
            array_column($embedded, 'id'),
            'First paint and the feed endpoint draw from the same queue in the same order',
        );
        self::assertStringContainsString('What is the wall showing?', $html);
    }

    public function testQuestionEndpointReturnsTheCurrentQuestion(): void
    {
        $this->pdo->exec("UPDATE settings SET question = 'Who wins the house cup?'");

        $response = $this->handle('GET', '/question');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $payload = json_decode((string) $response->getBody(), true, JSON_THROW_ON_ERROR);
        self::assertSame(['question' => 'Who wins the house cup?'], $payload);
    }

    // -- helpers ------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    private function feedPosts(int $count = 5): array
    {
        $response = $this->handle('POST', '/feed');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));

        $payload = json_decode((string) $response->getBody(), true, JSON_THROW_ON_ERROR);
        self::assertSame(['posts'], array_keys($payload), 'The feed payload wraps one key: posts');

        return $payload['posts'];
    }

    private function handle(string $method, string $path): \Psr\Http\Message\ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);

        return $this->app->handle($request);
    }

    private function seedAuthor(string $username, ?string $avatar = null): int
    {
        $statement = $this->pdo->prepare('INSERT INTO authors (username, avatar_url) VALUES (?, ?)');
        $statement->execute([$username, $avatar]);

        return (int) $this->pdo->lastInsertId();
    }

    private function seedPost(string $author, int $engagement, ?string $image = null, string $status = 'approved'): int
    {
        $authorId = (int) $this->pdo->query(
            "SELECT id FROM authors WHERE username = '{$author}'"
        )->fetchColumn();

        $statement = $this->pdo->prepare(
            'INSERT INTO posts (author_id, body, image_url, engagement, status) VALUES (?, ?, ?, ?, ?)'
        );
        $statement->execute([$authorId, 'body of ' . $author, $image, $engagement, $status]);

        return (int) $this->pdo->lastInsertId();
    }
}
