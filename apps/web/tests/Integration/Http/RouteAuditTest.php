<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Http;

use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Api\Audit\RouteAuditClassifier;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

/**
 * No route of web is audited, for one reason, and a new one is not either.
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

    public function testANewRouteIsNotAuditedForTheReasonOfTheApplication(): void
    {
        self::assertSame([], $this->classifier()->violations(self::newRoute()));
        self::assertEquals(
            new RouteAudit(AuditClassification::NotAudited, reason: 'web holds no data: every read reaches a service API, which records it.'),
            $this->classifier()->classify('new_route', new Route('/new')),
        );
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
