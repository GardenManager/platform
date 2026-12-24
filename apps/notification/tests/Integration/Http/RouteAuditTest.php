<?php

declare(strict_types=1);

namespace GardenManager\Notification\Tests\Integration\Http;

use GardenManager\Platform\Api\Audit\RouteAuditClassifier;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

/**
 * Every route has an audit classification, and one without it fails here by its name.
 */
#[CoversNothing]
final class RouteAuditTest extends KernelTestCase
{
    public function testEveryRouteHasAnAuditClassification(): void
    {
        self::bootKernel();
        $router = self::getContainer()->get(RouterInterface::class);
        self::assertInstanceOf(RouterInterface::class, $router);

        self::assertSame([], $this->classifier()->violations($router->getRouteCollection()));
    }

    public function testARouteWithoutAClassificationFailsByItsName(): void
    {
        self::assertSame(['new_route' => '/new has no audit classification.'], $this->classifier()->violations(self::newRoute()));
    }

    private function classifier(): RouteAuditClassifier
    {
        $classifier = self::getContainer()->get(RouteAuditClassifier::class);
        self::assertInstanceOf(RouteAuditClassifier::class, $classifier);

        return $classifier;
    }

    private static function newRoute(): RouteCollection
    {
        $routes = new RouteCollection();
        $routes->add('new_route', new Route('/new'));

        return $routes;
    }
}
