<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit;

use Doctrine\ORM\Events;
use GardenManager\Platform\Api\Audit\RouteAuditTable;
use GardenManager\Platform\Audit\Access\DenialLimit;
use GardenManager\Platform\Audit\Access\DenialMetrics;
use GardenManager\Platform\Audit\Access\DeniedAccessRecorder;
use GardenManager\Platform\Audit\Access\RecordDeniedAccessCommandHandler;
use GardenManager\Platform\Audit\Doctrine\AuditListener;
use GardenManager\Platform\Audit\Doctrine\EntityAudit;
use GardenManager\Platform\Audit\Messenger\FlushInCommand;
use GardenManager\Platform\Audit\Read\ReadMetrics;
use GardenManager\Platform\Audit\Read\ReadRecorder;
use GardenManager\Platform\Audit\Read\RecordSensitiveReadCommandHandler;
use GardenManager\Platform\Audit\Read\SensitiveReadRoutes;
use GardenManager\Platform\Audit\Read\SensitiveReads;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Messaging\BestEffort\BestEffortPublisher;
use GardenManager\Platform\Messaging\Outbox\CommandScope;
use GardenManager\Platform\Messaging\Outbox\EventEncoder;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use GardenManager\Platform\Persistence\Http\WritableReads;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use GardenManager\Platform\Tenancy\TenantContext;
use OpenTelemetry\API\Globals;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\KernelEvents;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The audit of data changes: AuditEmitter records a change of a resource of a tenant or of the cell as an audit event in
 * the outbox of PlatformMessagingBundle, and the listener of the entity manager records the creations, changes and
 * deletions of the entities marked #[Audited] with it, on every flush. On command.bus, right after CommandScope,
 * FlushInCommand flushes when the handler returns, so that the changes are recorded in the scope of their command.
 *
 * The audit of access: AccessAuditEmitter records the grants and revocations of permissions that a command makes, and
 * DeniedAccessRecorder every request that the membership gate, a declared permission or a voter denied, in a transaction
 * of its own, up to the limits of DenialLimit a minute for a principal in a tenant, outside every tenant and in all,
 * counted in Valkey through the application's Redis service.
 *
 * The audit of reads: ReadRecorder records every answer of a route classified as a read, by RouteAudit of platform-api.
 * A sensitive read goes into the outbox in the transaction of the request, which it makes writable, a standard one to
 * Kafka after the answer, which needs platform_messaging.best_effort.
 */
final class PlatformAuditBundle extends AbstractBundle
{
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('platform_api', ['route_audit' => ['records_reads' => true]]);
    }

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
        $services->set(EntityAudit::class)->args([service('doctrine.orm.entity_manager'), service(AuditEmitter::class)]);
        $services->set(FlushInCommand::class)
            ->args([service('doctrine')])
            ->tag('messenger.middleware', ['bus' => 'command.bus', 'after' => CommandScope::class]);
        $services->set(AccessAuditEmitter::class)->args([service(OutboxEmitter::class)]);
        $services->set(RecordDeniedAccessCommandHandler::class)
            ->args([service(AccessAuditEmitter::class)])
            ->tag('messenger.message_handler', ['bus' => 'command.bus']);
        $services->set(DenialLimit::class)->args([service('Redis'), service('clock')]);
        $services->set(DenialMetrics::class)->args([inline_service()->factory([Globals::class, 'meterProvider'])]);
        $services->set(DeniedAccessRecorder::class)
            ->args([
                service(TenantContext::class),
                service(CurrentPrincipal::class),
                service(TenantTransaction::class),
                service(CommandBus::class),
                service(DenialLimit::class),
                service(DenialMetrics::class),
                service('doctrine'),
                service('logger'),
            ])
            ->tag('kernel.event_listener', ['event' => KernelEvents::EXCEPTION, 'priority' => DeniedAccessRecorder::PRIORITY]);

        $services->set(RecordSensitiveReadCommandHandler::class)
            ->args([service(OutboxEmitter::class)])
            ->tag('messenger.message_handler', ['bus' => 'command.bus']);
        $services->set(SensitiveReads::class)->args([
            service('request_stack'),
            service(RouteAuditTable::class),
            service(TenantRoutePrefix::class),
            service(TenantContext::class),
            service(CurrentPrincipal::class),
            service(CommandBus::class),
            service('doctrine'),
        ]);
        $services->set(SensitiveReadRoutes::class)->args([service(RouteAuditTable::class)]);
        $services->alias(WritableReads::class, SensitiveReadRoutes::class);
        $services->set(ReadMetrics::class)->args([inline_service()->factory([Globals::class, 'meterProvider'])]);
        $services->set(ReadRecorder::class)
            ->args([
                service(RouteAuditTable::class),
                service(TenantRoutePrefix::class),
                service(SensitiveReads::class),
                service(TenantTransaction::class),
                service(TenantContext::class),
                service(CurrentPrincipal::class),
                service(EventEncoder::class),
                service(BestEffortPublisher::class),
                service(ReadMetrics::class),
                service('logger'),
            ])
            ->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'onResponse', 'priority' => ReadRecorder::RESPONSE_PRIORITY])
            ->tag('kernel.event_listener', ['event' => KernelEvents::TERMINATE, 'method' => 'onTerminate']);
    }
}
