<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit;

use GardenManager\Platform\Observability\Log\NoTenant;
use GardenManager\Platform\Observability\Log\TenantIdSource;
use GardenManager\Platform\Tenancy\DependencyInjection\LogTenantPass;
use GardenManager\Platform\Tenancy\Http\TenantResolver;
use GardenManager\Platform\Tenancy\Log\ContextTenantId;
use GardenManager\Platform\Tenancy\PlatformTenancyBundle;
use GardenManager\Platform\Tenancy\Routing\RouteClassifier;
use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(PlatformTenancyBundle::class)]
#[CoversClass(LogTenantPass::class)]
final class PlatformTenancyBundleTest extends TestCase
{
    public function testTheContextIsResetBetweenRequestsAndMessages(): void
    {
        self::assertSame([['method' => 'reset']], $this->load()->getDefinition(TenantContext::class)->getTag('kernel.reset'));
    }

    public function testTheResolverListensAfterTheFirewall(): void
    {
        $resolver = $this->load()->getDefinition(TenantResolver::class);

        self::assertSame([['event' => 'kernel.request', 'priority' => 7]], $resolver->getTag('kernel.event_listener'));
        self::assertEquals([new Reference(TenantContext::class), new Reference(RouteClassifier::class)], $resolver->getArguments());
    }

    public function testTheTenantRoutesAreThoseOfTheApisByDefault(): void
    {
        $container = $this->load();

        self::assertSame(['/v1/tenants/{tenantId}'], $container->getDefinition(TenantRoutePrefix::class)->getArguments());
        self::assertEquals([new Reference(TenantRoutePrefix::class), [], []], $container->getDefinition(RouteClassifier::class)->getArguments());
    }

    public function testTakesThePrefixAndTheTenantLessRoutesOfTheApplication(): void
    {
        $container = $this->load([
            'route_prefix' => '/t/{tenant}',
            'tenant_less_routes' => ['platform_api_liveness' => 'Health checks answer for the service.'],
            'tenant_less_resources' => ['Vendor\\Error' => 'Errors describe a failed request.'],
        ]);

        self::assertSame(['/t/{tenant}'], $container->getDefinition(TenantRoutePrefix::class)->getArguments());
        self::assertEquals(
            [new Reference(TenantRoutePrefix::class), ['platform_api_liveness' => 'Health checks answer for the service.'], ['Vendor\\Error' => 'Errors describe a failed request.']],
            $container->getDefinition(RouteClassifier::class)->getArguments(),
        );
    }

    public function testRefusesAPrefixWithoutTheVariableOfTheTenant(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('is no tenant route prefix such as /v1/tenants/{tenantId}');

        $this->load(['route_prefix' => '/v1/tenants']);
    }

    public function testRefusesATenantLessRouteWithoutAReason(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->load(['tenant_less_routes' => ['platform_api_liveness' => '']]);
    }

    public function testRefusesATenantLessResourceWithoutAReason(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->load(['tenant_less_resources' => ['Vendor\\Error' => '']]);
    }

    public function testTheLogLinesNameTheTenantOfTheContext(): void
    {
        $container = new ContainerBuilder();
        $container->setAlias(TenantIdSource::class, NoTenant::class);
        new PlatformTenancyBundle()->build($container);

        foreach ($container->getCompilerPassConfig()->getPasses() as $pass) {
            if ($pass instanceof LogTenantPass) {
                $pass->process($container);
            }
        }

        self::assertSame(ContextTenantId::class, (string) $container->getAlias(TenantIdSource::class));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = new PlatformTenancyBundle()->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([$config], $container);

        return $container;
    }
}
