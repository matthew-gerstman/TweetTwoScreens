<?php

declare(strict_types=1);

namespace App;

use App\Database\ConnectionFactory;
use App\Http\FeedController;
use App\Http\MonitorController;
use App\Http\WallController;
use DI\Container;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;
use Twig\Loader\FilesystemLoader;

/**
 * Assembles the application: DI container, Twig, and route table.
 *
 * Kept framework-configuration-only by design — all product behavior lives in
 * the services under App\* and the controllers under App\Http\*.
 */
final class AppBuilder
{
    public static function build(): App
    {
        $container = new Container();

        $container->set(Twig::class, static function (): Twig {
            return new Twig(
                new FilesystemLoader(__DIR__ . '/../templates'),
                ['cache' => false],
            );
        });

        // slim/twig-view's middleware resolves the renderer under the key 'view'.
        $container->set('view', static fn (Container $c): Twig => $c->get(Twig::class));

        $container->set(\PDO::class, static fn (): \PDO => ConnectionFactory::fromEnv());

        AppFactory::setContainer($container);
        $app = AppFactory::create();

        $app->add(TwigMiddleware::createFromContainer($app));
        $app->addRoutingMiddleware();
        // Local demo app: renderable errors on screen. The monitor is unauthenticated
        // by documented decision and must not be exposed beyond localhost.
        $app->addErrorMiddleware(true, true, true);

        $app->get('/', WallController::class)->setName('wall');
        $app->post('/feed', [FeedController::class, 'feed'])->setName('feed');
        $app->get('/question', [FeedController::class, 'question'])->setName('question');
        $app->get('/monitor', MonitorController::class)->setName('monitor');

        return $app;
    }
}
