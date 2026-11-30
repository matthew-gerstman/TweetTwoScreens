<?php

declare(strict_types=1);

namespace App\Http;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * Operator panel. Deliberately unauthenticated: the demo app is local-only by
 * documented decision (spec art_Niywp1Sb) — never expose beyond localhost.
 */
final class MonitorController
{
    public function __construct(private readonly Twig $view)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'monitor.html.twig', [
            'approved' => [],
            'pending' => [],
        ]);
    }
}
