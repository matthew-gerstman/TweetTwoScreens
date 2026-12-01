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

        // Operator panel — unauthenticated by documented, local-only decision.
        $app->get('/monitor', MonitorController::class)->setName('monitor');
        $app->get('/monitor/state', [MonitorController::class, 'state'])->setName('monitor_state');
        $app->post('/monitor/approve', [MonitorController::class, 'approve'])->setName('monitor_approve');
        $app->post('/monitor/push', [MonitorController::class, 'push'])->setName('monitor_push');
        $app->post('/monitor/remove', [MonitorController::class, 'remove'])->setName('monitor_remove');
        $app->post('/monitor/allow', [MonitorController::class, 'allow'])->setName('monitor_allow');
        $app->post('/monitor/allow/remove', [MonitorController::class, 'allowRemove'])->setName('monitor_allow_remove');
        $app->post('/monitor/block', [MonitorController::class, 'block'])->setName('monitor_block');
        $app->post('/monitor/block/remove', [MonitorController::class, 'blockRemove'])->setName('monitor_block_remove');
        $app->post('/monitor/keywords/add', [MonitorController::class, 'addKeyword'])->setName('monitor_keywords_add');
        $app->post('/monitor/keywords/remove', [MonitorController::class, 'removeKeyword'])->setName('monitor_keywords_remove');
        $app->post('/monitor/banned-words/add', [MonitorController::class, 'addBannedWord'])->setName('monitor_banned_words_add');
        $app->post('/monitor/banned-words/remove', [MonitorController::class, 'removeBannedWord'])->setName('monitor_banned_words_remove');
        $app->post('/monitor/question', [MonitorController::class, 'question'])->setName('monitor_question');
        $app->post('/monitor/toggles', [MonitorController::class, 'toggles'])->setName('monitor_toggles');

        return $app;
    }
}
