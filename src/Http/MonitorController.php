<?php

declare(strict_types=1);

namespace App\Http;

use App\Moderation\Moderator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * Operator panel. Deliberately unauthenticated: the demo app is local-only by
 * documented decision (spec art_Niywp1Sb) — never expose beyond localhost.
 *
 * The page is a shell; everything it renders comes from one JSON payload
 * (GET /monitor/state) through one client renderer, and every action answers
 * JSON. This avoids the legacy server-render/JSON-rerender duality the
 * original author called his biggest mistake (R1 §1).
 */
final class MonitorController
{
    public function __construct(
        private readonly Twig $view,
        private readonly \PDO $pdo,
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'monitor.html.twig');
    }

    public function state(Request $request, Response $response): Response
    {
        return $this->json($response, $this->moderator()->board());
    }

    public function approve(Request $request, Response $response): Response
    {
        return $this->guard($response, function () use ($request, $response): Response {
            $id = $this->postId($request);

            return $this->moderator()->approve($id)
                ? $this->ok($response)
                : $this->postError($response, $id, 'Only pending posts can be approved.');
        });
    }

    public function push(Request $request, Response $response): Response
    {
        return $this->guard($response, function () use ($request, $response): Response {
            $id = $this->postId($request);

            return $this->moderator()->push($id)
                ? $this->ok($response)
                : $this->postError($response, $id, 'Only approved posts can be pushed to the wall.');
        });
    }

    public function remove(Request $request, Response $response): Response
    {
        return $this->guard($response, function () use ($request, $response): Response {
            $id = $this->postId($request);

            return $this->moderator()->remove($id)
                ? $this->ok($response)
                : $this->error($response, 404, "Post {$id} does not exist.");
        });
    }

    public function allow(Request $request, Response $response): Response
    {
        return $this->guard($response, function () use ($request, $response): Response {
            $username = $this->username($request);

            return $this->json($response, [
                'ok' => true,
                'added' => $this->moderator()->allowAuthor($username),
            ]);
        });
    }

    public function block(Request $request, Response $response): Response
    {
        return $this->guard($response, function () use ($request, $response): Response {
            $username = $this->username($request);
            $result = $this->moderator()->blockAuthor($username);

            return $this->json($response, ['ok' => true, ...$result]);
        });
    }

    public function allowRemove(Request $request, Response $response): Response
    {
        return $this->guard($response, function () use ($request, $response): Response {
            $username = $this->username($request);

            return $this->json($response, [
                'ok' => true,
                'removed' => $this->moderator()->disallowAuthor($username),
            ]);
        });
    }

    public function blockRemove(Request $request, Response $response): Response
    {
        return $this->guard($response, function () use ($request, $response): Response {
            $username = $this->username($request);

            return $this->json($response, [
                'ok' => true,
                'removed' => $this->moderator()->unblockAuthor($username),
            ]);
        });
    }

    public function addKeyword(Request $request, Response $response): Response
    {
        return $this->guard($response, function () use ($request, $response): Response {
            $phrase = $this->field($request, 'phrase');

            return $this->json($response, [
                'ok' => true,
                'added' => $this->moderator()->addKeyword($phrase),
            ]);
        });
    }

    public function removeKeyword(Request $request, Response $response): Response
    {
        return $this->guard($response, function () use ($request, $response): Response {
            $phrase = $this->field($request, 'phrase');

            return $this->json($response, [
                'ok' => true,
                'removed' => $this->moderator()->removeKeyword($phrase),
            ]);
        });
    }

    public function addBannedWord(Request $request, Response $response): Response
    {
        return $this->guard($response, function () use ($request, $response): Response {
            $word = $this->field($request, 'word');

            return $this->json($response, [
                'ok' => true,
                'added' => $this->moderator()->addBannedWord($word),
            ]);
        });
    }

    public function removeBannedWord(Request $request, Response $response): Response
    {
        return $this->guard($response, function () use ($request, $response): Response {
            $word = $this->field($request, 'word');

            return $this->json($response, [
                'ok' => true,
                'removed' => $this->moderator()->removeBannedWord($word),
            ]);
        });
    }

    public function question(Request $request, Response $response): Response
    {
        return $this->guard($response, function () use ($request, $response): Response {
            $body = $this->body($request);
            if (!\array_key_exists('question', $body) || !\is_string($body['question'])) {
                return $this->error($response, 400, "A 'question' string is required.");
            }

            $this->moderator()->setQuestion($body['question']);

            return $this->ok($response);
        });
    }

    public function toggles(Request $request, Response $response): Response
    {
        return $this->guard($response, function () use ($request, $response): Response {
            $body = $this->body($request);
            $autoApprove = $this->toggle($body, 'autoApprove');
            $showWall = $this->toggle($body, 'showWall');

            if ($autoApprove === null && $showWall === null) {
                return $this->error($response, 400, 'Provide autoApprove or showWall.');
            }

            $this->moderator()->setToggles($autoApprove, $showWall);

            return $this->ok($response);
        });
    }

    // -- helpers ------------------------------------------------------------

    private function moderator(): Moderator
    {
        return new Moderator($this->pdo);
    }

    /**
     * Input validation failures (a missing id, an empty username) answer 400
     * JSON instead of leaking a framework error page.
     */
    private function guard(Response $response, callable $action): Response
    {
        try {
            return $action();
        } catch (\InvalidArgumentException $e) {
            return $this->error($response, 400, $e->getMessage());
        }
    }

    /**
     * Distinguishes a missing post (404) from an invalid transition (409).
     */
    private function postError(Response $response, int $id, string $conflictMessage): Response
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM posts WHERE id = ?');
        $statement->execute([$id]);

        return ((int) $statement->fetchColumn()) === 0
            ? $this->error($response, 404, "Post {$id} does not exist.")
            : $this->error($response, 409, $conflictMessage);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Request $request): array
    {
        $decoded = json_decode((string) $request->getBody(), true);

        return \is_array($decoded) ? $decoded : [];
    }

    private function postId(Request $request): int
    {
        $id = $this->body($request)['id'] ?? null;

        if (!\is_numeric($id) || (int) $id < 1) {
            throw new \InvalidArgumentException('A numeric post id is required.');
        }

        return (int) $id;
    }

    private function username(Request $request): string
    {
        return $this->validatedText($request, 'username', 50);
    }

    private function field(Request $request, string $key): string
    {
        return $this->validatedText($request, $key, 100);
    }

    private function validatedText(Request $request, string $key, int $maxLength): string
    {
        $value = trim((string) ($this->body($request)[$key] ?? ''));
        if ($value === '' || mb_strlen($value) > $maxLength) {
            throw new \InvalidArgumentException("A '{$key}' of at most {$maxLength} characters is required.");
        }

        return $value;
    }

    /**
     * A toggle field from the body: true/false, or absent/null (leave it).
     */
    private function toggle(array $body, string $key): ?bool
    {
        $value = $body[$key] ?? null;

        return \is_bool($value) ? $value : null;
    }

    private function ok(Response $response): Response
    {
        return $this->json($response, ['ok' => true]);
    }

    private function error(Response $response, int $status, string $message): Response
    {
        return $this->json($response->withStatus($status), ['ok' => false, 'error' => $message]);
    }

    private function json(Response $response, mixed $payload): Response
    {
        $response->getBody()->write(
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );

        return $response->withHeader('Content-Type', 'application/json');
    }
}
