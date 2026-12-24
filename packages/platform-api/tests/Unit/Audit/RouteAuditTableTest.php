<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Unit\Audit;

use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Api\Audit\RouteAuditClassifier;
use GardenManager\Platform\Api\Audit\RouteAuditTable;
use GardenManager\Platform\Api\Tests\Fixture\Audit\ClassifiedController;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\ConfigCacheFactory;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

#[CoversClass(RouteAuditTable::class)]
final class RouteAuditTableTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/platform-api-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->cacheDir);
    }

    public function testGivesTheClassificationOfEachRouteAndKeepsItForTheNextWorker(): void
    {
        $owner = new RouteAudit(AuditClassification::SensitiveRead, 'garden.owner', id: 'owner');
        $health = new RouteAudit(AuditClassification::NotAudited, reason: 'A probe.');

        $this->table($this->router(1))->warmUp($this->cacheDir);
        $table = $this->table($this->router(0));

        self::assertEquals([$owner, $health], [$table->of('owner'), $table->of('health')]);
    }

    #[TestWith(['open', 'The route "open" has no audit classification.'])]
    #[TestWith(['unknown', 'The route "unknown" is no route of the router.'])]
    public function testARouteWithoutAClassificationIsRefusedByItsName(string $route, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs($message);

        $this->table($this->router(1))->of($route);
    }

    private function table(RouterInterface $router): RouteAuditTable
    {
        return new RouteAuditTable($router, new RouteAuditClassifier(['health' => 'A probe.'], recordsReads: true), new ConfigCacheFactory(false), $this->cacheDir);
    }

    private function router(int $loads): RouterInterface
    {
        $routes = new RouteCollection();
        $routes->add('owner', new Route('/owners/{owner}', ['_controller' => ClassifiedController::class . '::owner'], methods: ['GET']));
        $routes->add('health', new Route('/health'));
        $routes->add('open', new Route('/open'));
        $router = $this->createMock(RouterInterface::class);
        $router->expects($this->exactly($loads))->method('getRouteCollection')->willReturn($routes);

        return $router;
    }
}
