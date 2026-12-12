<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\DependencyInjection;

use GardenManager\Platform\Observability\Log\TenantIdSource;
use GardenManager\Platform\Tenancy\Log\ContextTenantId;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Makes the log lines name the tenant of the TenantContext, in place of the NoTenant of platform-observability,
 * whichever bundle loads first.
 */
final class LogTenantPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $container->setAlias(TenantIdSource::class, ContextTenantId::class);
    }
}
