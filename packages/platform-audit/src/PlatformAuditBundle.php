<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit;

use Doctrine\ORM\Events;
use GardenManager\Platform\Audit\Doctrine\AuditListener;
use GardenManager\Platform\Audit\Messenger\FlushInCommand;
use GardenManager\Platform\Messaging\Outbox\CommandScope;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The audit of data changes: AuditEmitter records a change of a resource of a tenant as an audit event in the outbox
 * of PlatformMessagingBundle, and the listener of the entity manager records the creations, changes and deletions of
 * the entities marked #[Audited] with it, on every flush. On command.bus, right after CommandScope, FlushInCommand
 * flushes when the handler returns, so that the changes are recorded in the scope of their command.
 */
final class PlatformAuditBundle extends AbstractBundle
{
    /** @param array<array-key, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $services->set(AuditEmitter::class)->args([service(OutboxEmitter::class)]);
        $services->set(AuditListener::class)
            ->args([service(AuditEmitter::class)])
            ->tag('doctrine.event_listener', ['event' => Events::onFlush])
            ->tag('doctrine.event_listener', ['event' => Events::postFlush])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->set(FlushInCommand::class)
            ->args([service('doctrine')])
            ->tag('messenger.middleware', ['bus' => 'command.bus', 'after' => CommandScope::class]);
    }
}
