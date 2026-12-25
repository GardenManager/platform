<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\Http;

use GardenManager\Platform\Api\OpenApi\ApiOperation;
use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\Tenancy\Http\TenantProblems;
use GardenManager\Platform\Tenancy\Routing\RouteClassifier;
use GardenManager\Platform\Tenancy\Routing\RouteTenancyTable;
use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use GardenManager\Platform\Tenancy\Tests\Fixture\StaticRouter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\ConfigCacheFactory;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

#[CoversClass(TenantProblems::class)]
final class TenantProblemsTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/platform-tenancy-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->cacheDir);
    }

    /**
     * @param array<string, int> $problems the status by type
     */
    #[TestWith(['garden', true, true, ['tenant-access-revoked' => 403, 'tenant-not-found' => 404, 'tenant-provisioning' => 409, 'tenant-provisioning-failed' => 409, 'tenant-suspended' => 403, 'tenant-deleting' => 410]])]
    #[TestWith(['garden', true, false, ['tenant-access-revoked' => 403]])]
    #[TestWith(['garden', false, true, ['tenant-not-found' => 404, 'tenant-provisioning' => 409, 'tenant-provisioning-failed' => 409, 'tenant-suspended' => 403, 'tenant-deleting' => 410]])]
    #[TestWith(['me', true, true, []])]
    public function testATenantScopedOperationHasTheProblemsOfItsGates(string $route, bool $membershipGate, bool $statusGate, array $problems): void
    {
        $routes = new RouteCollection();
        $routes->add('garden', new Route('/v1/tenants/{tenantId}/garden'));
        $routes->add('me', new Route('/v1/me'));
        $table = new RouteTenancyTable(new StaticRouter($routes), new RouteClassifier(new TenantRoutePrefix('/v1/tenants/{tenantId}'), ['me' => 'A user spans tenants.']), new ConfigCacheFactory(false), $this->cacheDir);

        $declared = array_map(static fn(DeclaredProblem $problem): array => [$problem->type, $problem->status], iterator_to_array(new TenantProblems($table, $membershipGate, $statusGate)->problems(new ApiOperation($route, 'GET', '/')), false));

        self::assertSame($problems, array_column($declared, 1, 0));
    }
}
