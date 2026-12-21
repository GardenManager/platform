<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\DependencyInjection;

use GardenManager\Platform\Tenancy\Http\TenantResolver;
use GardenManager\Platform\Tenancy\Membership\TenantMembership;
use LogicException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Requires a TenantMembership for the membership gate, in every environment.
 */
final class TenantMembershipPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(TenantResolver::class)) {
            return;
        }
        $membership = $container->getDefinition(TenantResolver::class)->getArguments()[3] ?? null;
        if ($membership instanceof Reference && !$container->has((string) $membership)) {
            throw new LogicException(sprintf(
                'The membership gate has no %s; load a bundle that provides it, such as PlatformAuthzBundle, or disable platform_tenancy.membership_gate with a reason.',
                TenantMembership::class,
            ));
        }
    }
}
