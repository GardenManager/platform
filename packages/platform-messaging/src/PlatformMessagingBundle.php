<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging;

use GardenManager\Platform\Messaging\Outbox\CommandScope;
use GardenManager\Platform\Messaging\Outbox\EventTrace;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use GardenManager\Platform\Messaging\Outbox\RepresentedUser;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class PlatformMessagingBundle extends AbstractBundle
{
    /** @param array<array-key, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $connection = service('platform_persistence.tenant_connection');
        $services->set(CommandScope::class)
            ->args([$connection])
            ->tag('messenger.middleware', ['bus' => 'command.bus', 'after' => 'doctrine_transaction'])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->set(EventTrace::class)->args([service('request_stack')]);
        $services->set(OutboxEmitter::class)->args([
            $connection,
            service(CommandScope::class),
            service(TenantContext::class),
            service(EventTrace::class),
            service(RepresentedUser::class)->nullOnInvalid(),
            $builder->getParameter('kernel.environment') === 'test' ? '%kernel.project_dir%/../../contracts/events' : null,
        ]);
    }
}
