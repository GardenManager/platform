<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability;

use GardenManager\Platform\Observability\Trace\RequestTraceContext;
use GardenManager\Platform\Observability\Trace\TraceContext;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The trace context of each request as the TraceContext service. An application sends it with the calls of an HTTP
 * client by decorating that client with TraceContextHttpClient.
 */
final class PlatformObservabilityBundle extends AbstractBundle
{
    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $services->set(RequestTraceContext::class)
            ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onKernelRequest', 'priority' => RequestTraceContext::PRIORITY])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->alias(TraceContext::class, RequestTraceContext::class);
    }
}
