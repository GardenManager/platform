<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Unit\Checker;

use GardenManager\Platform\Api\OpenApi\ApiOperation;
use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\Authz\Checker\PermissionCheckProblems;
use GardenManager\Platform\Authz\Tests\Fixture\OpenApi\TenantProvider;
use GardenManager\Platform\Cqrs\OpenApi\OperationMessages;
use GardenManager\Platform\Tenancy\Routing\RouteClassifier;
use GardenManager\Platform\Tenancy\Routing\RouteTenancyTable;
use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\ConfigCacheFactory;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

#[CoversClass(PermissionCheckProblems::class)]
final class PermissionCheckProblemsTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/platform-authz-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->cacheDir);
    }

    /**
     * @param list<class-string> $handlers
     * @param list<int>          $statuses
     */
    #[TestWith(['garden', [], [503]])]
    #[TestWith(['me', [TenantProvider::class], [503]])]
    #[TestWith(['me', [], []])]
    public function testAnOperationWithACheckCanFindOpenFgaUnavailable(string $route, array $handlers, array $statuses): void
    {
        $routes = new RouteCollection();
        $routes->add('garden', new Route('/v1/tenants/{tenantId}/garden'));
        $routes->add('me', new Route('/v1/me'));
        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($routes);
        $table = new RouteTenancyTable($router, new RouteClassifier(new TenantRoutePrefix('/v1/tenants/{tenantId}'), ['me' => 'A user spans tenants.']), new ConfigCacheFactory(false), $this->cacheDir);

        $problems = new PermissionCheckProblems($table, new OperationMessages())->problems(new ApiOperation($route, 'GET', '/', $handlers));

        self::assertSame($statuses, array_map(static fn(DeclaredProblem $problem): int => $problem->status, [...$problems]));
    }
}
