<?php

declare(strict_types=1);

namespace GardenManager\Platform\Translation\Tests\Unit;

use GardenManager\Platform\Translation\Console\LintTranslationConventionsCommand;
use GardenManager\Platform\Translation\PlatformTranslationBundle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(PlatformTranslationBundle::class)]
final class PlatformTranslationBundleTest extends TestCase
{
    public function testTheBundleRegistersTheCheckOfTheConventionsAsACommand(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = new PlatformTranslationBundle()->getContainerExtension();
        self::assertNotNull($extension);

        $extension->load([], $container);

        $tags = $container->getDefinition(LintTranslationConventionsCommand::class)->getTag('console.command');
        self::assertSame([['command' => 'lint:translation-conventions', 'description' => LintTranslationConventionsCommand::DESCRIPTION]], $tags);
    }
}
