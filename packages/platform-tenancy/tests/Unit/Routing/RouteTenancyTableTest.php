<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\Routing;

use GardenManager\Platform\Tenancy\Routing\RouteClassifier;
use GardenManager\Platform\Tenancy\Routing\RouteKind;
use GardenManager\Platform\Tenancy\Routing\RouteTenancyTable;
use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use GardenManager\Platform\Tenancy\Tests\Fixture\ProbeController;
use GardenManager\Platform\Tenancy\Tests\Fixture\StaticRouter;
use GardenManager\Platform\Tenancy\Tests\Fixture\TenantLessController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Config\ConfigCacheFactory;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

#[CoversClass(RouteTenancyTable::class)]
final class RouteTenancyTableTest extends TestCase
{
    private string $cacheDir;
    private string $routesFile;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/platform-tenancy-' . bin2hex(random_bytes(8));
        $this->routesFile = $this->cacheDir . '/routes.yaml';
        mkdir($this->cacheDir);
        file_put_contents($this->routesFile, 'routes');
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->cacheDir, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if ($file instanceof SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($this->cacheDir);
    }

    public function testGivesTheTenancyEachRouteDeclares(): void
    {
        $table = $this->table($router = $this->router(), debug: false);

        self::assertSame(RouteKind::TenantScoped, $table->tenancy('tenant')->kind);
        self::assertSame([RouteKind::TenantLess, 'The probe of a tenant-less class.'], [$table->tenancy('home')->kind, $table->tenancy('home')->reason]);
        self::assertSame(RouteKind::Unclassified, $table->tenancy('gardens')->kind);
        self::assertSame([RouteKind::Unclassified, 'is no route of the router.'], [$table->tenancy('unknown')->kind, $table->tenancy('unknown')->reason]);
        self::assertSame(1, $router->loads);
    }

    public function testKeepsTheTableInTheCacheDirectoryForTheNextWorker(): void
    {
        $this->table($this->router(), debug: false)->warmUp($this->cacheDir);
        self::assertFileExists($this->cacheDir . '/' . RouteTenancyTable::FILE);

        $router = $this->router();
        $table = $this->table($router, debug: false);

        self::assertSame(RouteKind::TenantLess, $table->tenancy('home')->kind);
        self::assertSame(0, $router->loads);
    }

    public function testBuildsTheTableAgainInDebugModeWhenTheRoutesChanged(): void
    {
        $this->table($this->router(), debug: true)->tenancy('home');
        touch($this->routesFile, time() + 10);
        clearstatcache();

        $router = $this->router();
        $this->table($router, debug: true)->tenancy('home');

        self::assertSame(1, $router->loads);
    }

    public function testIsAnOptionalWarmer(): void
    {
        self::assertTrue($this->table($this->router(), debug: false)->isOptional());
    }

    private function table(StaticRouter $router, bool $debug): RouteTenancyTable
    {
        return new RouteTenancyTable(
            $router,
            new RouteClassifier(new TenantRoutePrefix('/t/{tenant}')),
            new ConfigCacheFactory($debug),
            $this->cacheDir,
        );
    }

    private function router(): StaticRouter
    {
        $routes = new RouteCollection();
        $routes->add('tenant', new Route('/t/{tenant}/gardens', ['_controller' => ProbeController::class . '::tenant']));
        $routes->add('home', new Route('/', ['_controller' => TenantLessController::class]));
        $routes->add('gardens', new Route('/gardens', ['_controller' => ProbeController::class . '::tenant']));
        $routes->addResource(new FileResource($this->routesFile));

        return new StaticRouter($routes);
    }
}
