<?php

declare(strict_types=1);

namespace App\Http;

use App\Feed\FeedQueue;
use App\Feed\PostFormatter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * Public wall.
 *
 * The first batch travels inside the page as the EXACT JSON the /feed
 * endpoint emits — same contract, same renderer (the browser JS renders the
 * embedded batch and every polled batch through one function). The legacy
 * app rendered PHP arrays with one set of keys, then re-fetched JSON with
 * different keys and refreshed rows broke (R1 §1); here only one shape
 * exists anywhere.
 */
final class WallController
{
    /** Legacy first paint drew 10 posts before polling took over. */
    private const FIRST_BATCH_SIZE = 10;

    public function __construct(
        private readonly Twig $view,
        private readonly \PDO $pdo,
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $queue = new FeedQueue($this->pdo);
        $posts = array_map(
            PostFormatter::toContract(...),
            $queue->take(self::FIRST_BATCH_SIZE),
        );

        $row = $this->pdo->query('SELECT question FROM settings LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        $question = $row === false ? null : $row['question'];

        return $this->view->render($response, 'wall.html.twig', [
            'question' => $question,
            'posts' => $posts,
        ]);
    }
}
