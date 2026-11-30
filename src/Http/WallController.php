<?php

declare(strict_types=1);

namespace App\Http;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * Public wall. Skeleton pass renders the shell; the feed engine deliverable
 * supplies the first-paint batch through the shared JSON contract.
 */
final class WallController
{
    public function __construct(private readonly Twig $view)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'wall.html.twig', [
            'question' => null,
            'posts' => [],
        ]);
    }
}
