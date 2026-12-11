<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit;

use GardenManager\Platform\Observability\PlatformObservabilityBundle;
use GardenManager\Platform\Observability\Trace\CurrentSpanTraceContext;
use GardenManager\Platform\Observability\Trace\TraceContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(PlatformObservabilityBundle::class)]
final class PlatformObservabilityBundleTest extends TestCase
{
    public function testTheTraceContextIsThatOfTheCurrentSpan(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = new PlatformObservabilityBundle()->getContainerExtension();
        self::assertNotNull($extension);

        $extension->load([], $container);

        self::assertTrue($container->hasDefinition(CurrentSpanTraceContext::class));
        self::assertSame(CurrentSpanTraceContext::class, (string) $container->getAlias(TraceContext::class));
    }
}
