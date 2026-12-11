<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability;

use GardenManager\Platform\Observability\Trace\CurrentSpanTraceContext;
use GardenManager\Platform\Observability\Trace\TraceContext;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * The trace context of the current span as the TraceContext service. Tracing itself is set up by
 * OpenTelemetry\Telemetry when the package is autoloaded, before the kernel exists.
 */
final class PlatformObservabilityBundle extends AbstractBundle
{
    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $services->set(CurrentSpanTraceContext::class);
        $services->alias(TraceContext::class, CurrentSpanTraceContext::class);
    }
}
