<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Unit;

use GardenManager\Platform\Authz\Membership\CheckedTenantMembership;
use GardenManager\Platform\Authz\PlatformAuthzBundle;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Tenancy\Membership\TenantMembership;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(PlatformAuthzBundle::class)]
final class PlatformAuthzBundleTest extends TestCase
{
    public function testTheMembershipGateAsksThePermissionCheckerOfTheApplication(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'prod');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = new PlatformAuthzBundle()->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([[]], $container);

        self::assertSame(CheckedTenantMembership::class, (string) $container->getAlias(TenantMembership::class));
        self::assertEquals(
            [new Reference(CurrentPrincipal::class), new Reference(PermissionChecker::class)],
            $container->getDefinition(CheckedTenantMembership::class)->getArguments(),
        );
    }
}
