<?php

declare(strict_types=1);

namespace App;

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

        $container->set(\PDO::class, static function (): \PDO {
            $host = getenv('DB_HOST') ?: '127.0.0.1';
            $name = getenv('DB_NAME') ?: 'tweettwoscreens';
            $user = getenv('DB_USER') ?: 'tweettwoscreens';
            $pass = getenv('DB_PASS') ?: 'tweettwoscreens';

            $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $name);

            return new \PDO($dsn, $user, $pass, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        });

        AppFactory::setContainer($container);
        $app = AppFactory::create();

        $app->add(TwigMiddleware::createFromContainer($app));
        $app->addRoutingMiddleware();
        // Local demo app: renderable errors on screen. The monitor is unauthenticated
        // by documented decision and must not be exposed beyond localhost.
        $app->addErrorMiddleware(true, true, true);

        $app->get('/', WallController::class)->setName('wall');
        $app->get('/monitor', MonitorController::class)->setName('monitor');

        return $app;
    }
}
