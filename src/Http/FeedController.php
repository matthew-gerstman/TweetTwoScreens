<?php

declare(strict_types=1);

namespace App\Http;

use App\Feed\FeedQueue;
use App\Feed\PostFormatter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * JSON endpoints behind the public wall: the next batch of the feed and the
 * live event question.
 *
 * Both payloads come from the same PostFormatter contract as the wall's
 * server-rendered first paint — one shape everywhere (R1 §1).
 */
final class FeedController
{
    /** Per-batch size for polled /feed requests (legacy: 5). */
    private const BATCH_SIZE = 5;

    public function __construct(private readonly \PDO $pdo)
    {
    }

    public function feed(Request $request, Response $response): Response
    {
        $queue = new FeedQueue($this->pdo);
        $posts = array_map(
            PostFormatter::toContract(...),
            $queue->take(self::BATCH_SIZE),
        );

        $response->getBody()->write($this->json(['posts' => $posts]));

        return $response->withHeader('Content-Type', 'application/json');
    }

    public function question(Request $request, Response $response): Response
    {
        $row = $this->pdo->query('SELECT question FROM settings LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        $question = $row === false ? null : $row['question'];

        $response->getBody()->write($this->json(['question' => $question]));

        return $response->withHeader('Content-Type', 'application/json');
    }

    private function json(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
