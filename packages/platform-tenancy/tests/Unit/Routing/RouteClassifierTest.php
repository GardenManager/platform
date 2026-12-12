<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\Routing;

use GardenManager\Platform\Tenancy\Routing\RouteClassifier;
use GardenManager\Platform\Tenancy\Routing\RouteKind;
use GardenManager\Platform\Tenancy\Routing\RouteTenancy;
use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use GardenManager\Platform\Tenancy\Tests\Fixture\ProbeController;
use GardenManager\Platform\Tenancy\Tests\Fixture\TenantLessController;
use GardenManager\Platform\Tenancy\Tests\Fixture\TenantLessResource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

#[CoversClass(RouteClassifier::class)]
#[CoversClass(RouteTenancy::class)]
final class RouteClassifierTest extends TestCase
{
    public function testEveryRouteUnderThePrefixOrDeclaredTenantLessIsClassified(): void
    {
        $routes = self::routes([
            'tenant' => new Route('/v1/tenants/{tenantId}', ['_controller' => ProbeController::class . '::tenant']),
            'tenant_garden' => new Route('/v1/tenants/{tenantId}/gardens/{id}', ['_controller' => 'api_platform.symfony.main_controller']),
            'method' => new Route('/v1/probe', ['_controller' => ProbeController::class . '::tenantLess']),
            'method_array' => new Route('/v1/probe/array', ['_controller' => [ProbeController::class, 'tenantLess']]),
            'class' => new Route('/v1/tenant-less', ['_controller' => TenantLessController::class]),
            'resource' => new Route('/v1/me', ['_controller' => 'api_platform.symfony.main_controller', RouteClassifier::API_RESOURCE_CLASS => TenantLessResource::class]),
            'listed' => new Route('/health/live', ['_controller' => 'a.service::live']),
            'listed_resource' => new Route('/v1/errors/{status}', ['_controller' => 'api_platform.symfony.main_controller', RouteClassifier::API_RESOURCE_CLASS => 'Vendor\\Error']),
        ]);

        self::assertSame([], self::classifier()->violations($routes));
        $resource = $routes->get('listed_resource');
        self::assertNotNull($resource);
        self::assertSame('Errors describe a failed request.', self::classifier()->classify('listed_resource', $resource)->reason);
    }

    public function testARouteThatIsNeitherFailsTheCheck(): void
    {
        $routes = self::routes([
            'unmarked' => new Route('/v1/gardens', ['_controller' => ProbeController::class . '::tenant']),
            'service' => new Route('/v1/service', ['_controller' => 'a.service::unknown']),
            'resource' => new Route('/v1/resource', ['_controller' => 'api_platform.symfony.main_controller', RouteClassifier::API_RESOURCE_CLASS => 'Vendor\\Other']),
            'closure' => new Route('/v1/closure'),
            'tenants' => new Route('/v1/tenants', ['_controller' => ProbeController::class . '::tenant']),
        ]);

        self::assertSame([
            'closure' => '/v1/closure is neither under the tenant prefix /v1/tenants/{tenantId} nor declared #[TenantLess].',
            'resource' => '/v1/resource is neither under the tenant prefix /v1/tenants/{tenantId} nor declared #[TenantLess].',
            'service' => '/v1/service is neither under the tenant prefix /v1/tenants/{tenantId} nor declared #[TenantLess].',
            'tenants' => '/v1/tenants is neither under the tenant prefix /v1/tenants/{tenantId} nor declared #[TenantLess].',
            'unmarked' => '/v1/gardens is neither under the tenant prefix /v1/tenants/{tenantId} nor declared #[TenantLess].',
        ], self::classifier()->violations($routes));
    }

    public function testARouteThatIsBothFailsTheCheck(): void
    {
        $routes = self::routes([
            'marked' => new Route('/v1/tenants/{tenantId}/probe', ['_controller' => TenantLessController::class]),
            'listed' => new Route('/v1/tenants/{tenantId}/listed', ['_controller' => ProbeController::class . '::tenant']),
        ]);

        self::assertSame([
            'listed' => '/v1/tenants/{tenantId}/listed is under the tenant prefix /v1/tenants/{tenantId} and declared tenant-less.',
            'marked' => '/v1/tenants/{tenantId}/probe is under the tenant prefix /v1/tenants/{tenantId} and declared tenant-less.',
        ], self::classifier()->violations($routes));
    }

    public function testTheVariableOfTheTenantBelongsToThePrefix(): void
    {
        $routes = self::routes([
            'elsewhere' => new Route('/v1/gardens/{tenantId}', ['_controller' => TenantLessController::class]),
        ]);

        self::assertSame([
            'elsewhere' => '/v1/gardens/{tenantId} has the tenant variable {tenantId} outside the prefix /v1/tenants/{tenantId}.',
        ], self::classifier()->violations($routes));
    }

    public function testTheMethodDeclarationComesBeforeTheClassOne(): void
    {
        $tenancy = self::classifier()->classify('m', new Route('/m', ['_controller' => TenantLessController::class . '::method']));

        self::assertSame(RouteKind::TenantLess, $tenancy->kind);
        self::assertSame('The probe of a tenant-less method of a tenant-less class.', $tenancy->reason);
    }

    public function testClassifiesARouteAsDeclared(): void
    {
        $classifier = self::classifier();

        $scoped = $classifier->classify('tenant', new Route('/v1/tenants/{tenantId}/probe', ['_controller' => ProbeController::class . '::tenant']));
        $listed = $classifier->classify('listed', new Route('/health/live'));
        $unclassified = $classifier->classify('other', new Route('/v1/other', ['_controller' => ProbeController::class . '::tenant']));

        self::assertSame(RouteKind::TenantScoped, $scoped->kind);
        self::assertSame([RouteKind::TenantLess, 'Health checks answer for the service.'], [$listed->kind, $listed->reason]);
        self::assertSame([RouteKind::Unclassified, 'is neither under the tenant prefix /v1/tenants/{tenantId} nor declared #[TenantLess].'], [$unclassified->kind, $unclassified->reason]);
    }

    private static function classifier(): RouteClassifier
    {
        return new RouteClassifier(
            new TenantRoutePrefix('/v1/tenants/{tenantId}'),
            ['listed' => 'Health checks answer for the service.'],
            ['Vendor\\Error' => 'Errors describe a failed request.'],
        );
    }

    /**
     * @param array<string, Route> $routes
     */
    private static function routes(array $routes): RouteCollection
    {
        $collection = new RouteCollection();
        foreach ($routes as $name => $route) {
            $collection->add($name, $route);
        }

        return $collection;
    }
}
