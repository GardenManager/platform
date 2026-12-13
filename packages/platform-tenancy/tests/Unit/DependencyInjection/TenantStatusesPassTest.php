<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\DependencyInjection;

use GardenManager\Platform\Tenancy\DependencyInjection\TenantStatusesPass;
use GardenManager\Platform\Tenancy\Http\TenantStatusGate;
use GardenManager\Platform\Tenancy\Status\StubTenantStatuses;
use GardenManager\Platform\Tenancy\Status\TenantStatuses;
use GardenManager\Platform\Tenancy\Status\UnknownTenantStatuses;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(TenantStatusesPass::class)]
final class TenantStatusesPassTest extends TestCase
{
    #[TestWith(['prod'])]
    #[TestWith(['staging'])]
    public function testRequiresASourceForTheGateOutsideDevelopment(string $environment): void
    {
        $container = $this->container($environment, gate: true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(sprintf('The "%s" environment has no %s;', $environment, TenantStatuses::class));

        new TenantStatusesPass()->process($container);
    }

    public function testAcceptsAnAliasedSource(): void
    {
        $container = $this->container('prod', gate: true);
        $container->register(UnknownTenantStatuses::class, UnknownTenantStatuses::class);
        $container->setAlias(TenantStatuses::class, UnknownTenantStatuses::class);

        new TenantStatusesPass()->process($container);

        self::assertSame(UnknownTenantStatuses::class, (string) $container->getAlias(TenantStatuses::class));
    }

    public function testAnApplicationWithoutTheGateNeedsNoSource(): void
    {
        $container = $this->container('prod', gate: false);

        new TenantStatusesPass()->process($container);

        self::assertFalse($container->has(TenantStatuses::class));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function stubs(): iterable
    {
        yield 'the class' => [StubTenantStatuses::class];
        yield 'in other letter case with a leading backslash' => ['\\' . strtoupper(StubTenantStatuses::class)];
    }

    #[DataProvider('stubs')]
    public function testRefusesTheStubOutsideDevelopment(string $class): void
    {
        $container = $this->container('prod', gate: true);
        $container->register('statuses', $class);
        $container->setAlias(TenantStatuses::class, 'statuses');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('The service statuses is a ' . StubTenantStatuses::class . ', which runs in the dev and test environments only.');

        new TenantStatusesPass()->process($container);
    }

    #[TestWith(['dev'])]
    #[TestWith(['test'])]
    public function testAcceptsTheStubInDevelopment(string $environment): void
    {
        $container = $this->container($environment, gate: true);
        $container->register(StubTenantStatuses::class, StubTenantStatuses::class);
        $container->setAlias(TenantStatuses::class, StubTenantStatuses::class);

        new TenantStatusesPass()->process($container);

        self::assertSame(StubTenantStatuses::class, $container->findDefinition(TenantStatuses::class)->getClass());
    }

    private function container(string $environment, bool $gate): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', $environment);
        if ($gate) {
            $container->register(TenantStatusGate::class);
        }

        return $container;
    }
}
