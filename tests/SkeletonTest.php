<?php

declare(strict_types=1);

namespace App\Tests;

use App\AppBuilder;
use PHPUnit\Framework\TestCase;
use Slim\Interfaces\RouteInterface;
use Slim\App;

/**
 * Skeleton-level checks: the app assembles, and both screens are routed.
 */
final class SkeletonTest extends TestCase
{
    public function testBothScreensAreRouted(): void
    {
        $app = AppBuilder::build();

        $patterns = array_map(
            static fn (RouteInterface $route): string => $route->getPattern(),
            $app->getRouteCollector()->getRoutes(),
        );

        self::assertContains('/', $patterns, 'The public wall must be routed at /');
        self::assertContains('/monitor', $patterns, 'The operator panel must be routed at /monitor');
    }

    public function testAppAssembles(): void
    {
        self::assertInstanceOf(App::class, AppBuilder::build());
    }
}
