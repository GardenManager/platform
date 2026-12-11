<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit;

use GardenManager\Platform\Observability\PlatformObservabilityBundle;
use GardenManager\Platform\Observability\Trace\RequestTraceContext;
use GardenManager\Platform\Observability\Trace\TraceContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(PlatformObservabilityBundle::class)]
final class PlatformObservabilityBundleTest extends TestCase
{
    public function testTheTraceContextListensToEveryRequestAndIsResetAfterIt(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = new PlatformObservabilityBundle()->getContainerExtension();
        self::assertNotNull($extension);

        $extension->load([], $container);

        $definition = $container->getDefinition(RequestTraceContext::class);
        self::assertSame([['event' => 'kernel.request', 'method' => 'onKernelRequest', 'priority' => RequestTraceContext::PRIORITY]], $definition->getTag('kernel.event_listener'));
        self::assertSame([['method' => 'reset']], $definition->getTag('kernel.reset'));
        self::assertSame(RequestTraceContext::class, (string) $container->getAlias(TraceContext::class));
    }
}
