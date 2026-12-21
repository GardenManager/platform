<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\DependencyInjection;

use GardenManager\Platform\Tenancy\DependencyInjection\TenantMembershipPass;
use GardenManager\Platform\Tenancy\Http\TenantResolver;
use GardenManager\Platform\Tenancy\Membership\TenantMembership;
use GardenManager\Platform\Tenancy\Tests\Fixture\FixedTenantMembership;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(TenantMembershipPass::class)]
final class TenantMembershipPassTest extends TestCase
{
    #[TestWith(['prod'])]
    #[TestWith(['test'])]
    public function testRequiresAMembershipForTheGateInEveryEnvironment(string $environment): void
    {
        $container = $this->container($environment, gate: true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(sprintf('The membership gate has no %s;', TenantMembership::class));

        new TenantMembershipPass()->process($container);
    }

    public function testAcceptsAnAliasedMembership(): void
    {
        $container = $this->container('prod', gate: true);
        $container->register(FixedTenantMembership::class, FixedTenantMembership::class);
        $container->setAlias(TenantMembership::class, FixedTenantMembership::class);

        new TenantMembershipPass()->process($container);

        self::assertSame(FixedTenantMembership::class, (string) $container->getAlias(TenantMembership::class));
    }

    public function testAnApplicationWithoutTheGateNeedsNoMembership(): void
    {
        $container = $this->container('prod', gate: false);

        new TenantMembershipPass()->process($container);

        self::assertFalse($container->has(TenantMembership::class));
    }

    private function container(string $environment, bool $gate): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', $environment);
        $container->register(TenantResolver::class, TenantResolver::class)
            ->setArguments([null, null, null, $gate ? new Reference(TenantMembership::class) : null]);

        return $container;
    }
}
