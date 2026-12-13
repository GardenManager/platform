<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\DependencyInjection;

use GardenManager\Platform\Tenancy\Http\TenantStatusGate;
use GardenManager\Platform\Tenancy\PlatformTenancyBundle;
use GardenManager\Platform\Tenancy\Status\StubTenantStatuses;
use GardenManager\Platform\Tenancy\Status\TenantStatuses;
use LogicException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Outside the dev and test environments, requires a TenantStatuses for the status gate and refuses the stub.
 */
final class TenantStatusesPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $environment = $container->getParameter('kernel.environment');
        if (in_array($environment, PlatformTenancyBundle::DEVELOPMENT_ENVIRONMENTS, true)) {
            return;
        }
        if ($container->hasDefinition(TenantStatusGate::class) && !$container->has(TenantStatuses::class)) {
            throw new LogicException(sprintf(
                'The %s environment has no %s; alias it to the source of the statuses of the tenants, or disable platform_tenancy.status_gate with a reason.',
                (string) json_encode($environment),
                TenantStatuses::class,
            ));
        }
        foreach ($container->getDefinitions() as $id => $definition) {
            $class = $container->getParameterBag()->resolveValue($definition->getClass() ?? $id);
            if (is_string($class) && 0 === strcasecmp(ltrim($class, '\\'), StubTenantStatuses::class)) {
                throw new LogicException(sprintf(
                    'The service %s is a %s, which runs in the %s environments only.',
                    $id,
                    StubTenantStatuses::class,
                    implode(' and ', PlatformTenancyBundle::DEVELOPMENT_ENVIRONMENTS),
                ));
            }
        }
    }
}
