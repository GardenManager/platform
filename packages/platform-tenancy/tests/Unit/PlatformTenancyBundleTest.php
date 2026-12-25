<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit;

use GardenManager\Platform\Observability\Log\NoTenant;
use GardenManager\Platform\Observability\Log\TenantIdSource;
use GardenManager\Platform\Tenancy\DependencyInjection\LogTenantPass;
use GardenManager\Platform\Tenancy\DependencyInjection\TenantMembershipPass;
use GardenManager\Platform\Tenancy\DependencyInjection\TenantStatusesPass;
use GardenManager\Platform\Tenancy\Http\TenantResolver;
use GardenManager\Platform\Tenancy\Http\TenantStatusGate;
use GardenManager\Platform\Tenancy\Log\ContextTenantId;
use GardenManager\Platform\Tenancy\Membership\TenantMembership;
use GardenManager\Platform\Tenancy\PlatformTenancyBundle;
use GardenManager\Platform\Tenancy\Routing\RouteClassifier;
use GardenManager\Platform\Tenancy\Routing\RouteTenancyTable;
use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use GardenManager\Platform\Tenancy\Status\MemberTenantStatuses;
use GardenManager\Platform\Tenancy\Status\StubTenantStatuses;
use GardenManager\Platform\Tenancy\Status\TenantStatuses;
use GardenManager\Platform\Tenancy\Status\UnknownTenantStatuses;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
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
        self::assertEquals(
            [
                new Reference(TenantContext::class),
                new Reference(RouteTenancyTable::class),
                new Reference(TenantRoutePrefix::class),
                new Reference(TenantMembership::class),
                new Reference(MemberTenantStatuses::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ],
            $resolver->getArguments(),
        );
    }

    public function testADisabledMembershipGateWithAReasonAsksNoMembership(): void
    {
        $resolver = $this->load(['membership_gate' => ['enabled' => false, 'reason' => 'The APIs check the membership.']])->getDefinition(TenantResolver::class);

        self::assertNull($resolver->getArgument(3));
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith([" \t"])]
    public function testRefusesADisabledMembershipGateWithoutAReason(?string $reason): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('A disabled membership gate needs a reason.');

        $this->load(['membership_gate' => ['enabled' => false, 'reason' => $reason]]);
    }

    public function testChecksTheMembershipOfTheGateWhenTheContainerIsBuilt(): void
    {
        $container = new ContainerBuilder();
        new PlatformTenancyBundle()->build($container);

        self::assertNotSame([], array_filter($container->getCompilerPassConfig()->getBeforeOptimizationPasses(), static fn(object $pass): bool => $pass instanceof TenantMembershipPass));
    }

    public function testTheTableOfTheRoutesIsKeptInTheCacheDirectoryAndWarmedUp(): void
    {
        $table = $this->load()->getDefinition(RouteTenancyTable::class);

        self::assertEquals(
            [new Reference('router'), new Reference(RouteClassifier::class), new Reference('config_cache_factory'), '%kernel.cache_dir%'],
            $table->getArguments(),
        );
        self::assertTrue($table->hasTag('kernel.cache_warmer'));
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

    #[TestWith([''])]
    #[TestWith([" \t"])]
    public function testRefusesATenantLessRouteWithoutAReason(string $reason): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('A tenant-less route needs a reason');

        $this->load(['tenant_less_routes' => ['platform_api_liveness' => $reason]]);
    }

    #[TestWith([''])]
    #[TestWith([" \t"])]
    public function testRefusesATenantLessResourceWithoutAReason(string $reason): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('A tenant-less resource needs a reason');

        $this->load(['tenant_less_resources' => ['Vendor\\Error' => $reason]]);
    }

    public function testTheGateListensAfterTheRequestTransactionAndAsksTheStatuses(): void
    {
        $gate = $this->load()->getDefinition(TenantStatusGate::class);

        self::assertSame([['event' => 'kernel.request', 'priority' => 5]], $gate->getTag('kernel.event_listener'));
        self::assertEquals([new Reference(TenantContext::class), new Reference(TenantStatuses::class)], $gate->getArguments());
    }

    #[TestWith(['dev'])]
    #[TestWith(['test'])]
    public function testTheDevelopmentEnvironmentsDefaultToTheStub(string $environment): void
    {
        $container = $this->load(environment: $environment);

        self::assertSame(StubTenantStatuses::class, (string) $container->getAlias(TenantStatuses::class));
        self::assertEquals([new Reference('logger')], $container->getDefinition(StubTenantStatuses::class)->getArguments());
    }

    public function testAnyOtherEnvironmentHasNoDefaultSourceButTheUnknownStatuses(): void
    {
        $container = $this->load(environment: 'prod');

        self::assertFalse($container->has(TenantStatuses::class));
        self::assertFalse($container->has(StubTenantStatuses::class));
        self::assertTrue($container->has(UnknownTenantStatuses::class));
    }

    public function testADisabledGateWithAReasonListensToNothing(): void
    {
        $container = $this->load(['status_gate' => ['enabled' => false, 'reason' => 'The APIs enforce the status.']]);

        self::assertFalse($container->has(TenantStatusGate::class));
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith([" \t"])]
    public function testRefusesADisabledGateWithoutAReason(?string $reason): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('A disabled status gate needs a reason.');

        $this->load(['status_gate' => ['enabled' => false, 'reason' => $reason]]);
    }

    public function testChecksTheSourceOfTheStatusesWhenTheContainerIsBuilt(): void
    {
        $container = new ContainerBuilder();
        new PlatformTenancyBundle()->build($container);

        self::assertNotSame([], array_filter($container->getCompilerPassConfig()->getBeforeOptimizationPasses(), static fn(object $pass): bool => $pass instanceof TenantStatusesPass));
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
    private function load(array $config = [], string $environment = 'test'): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', $environment);
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = new PlatformTenancyBundle()->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([$config], $container);

        return $container;
    }
}
