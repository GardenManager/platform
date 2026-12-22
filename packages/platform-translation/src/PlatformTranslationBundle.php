<?php

declare(strict_types=1);

namespace GardenManager\Platform\Translation;

use GardenManager\Platform\Translation\Console\LintTranslationConventionsCommand;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The command lint:translation-conventions of an application with templates and translations, for its dev and test
 * environments. Needs TwigBundle and the translator of the framework.
 */
final class PlatformTranslationBundle extends AbstractBundle
{
    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->services()->set(LintTranslationConventionsCommand::class)
            ->args([service('twig'), service('translation.extractor'), '%kernel.project_dir%'])
            ->tag('console.command', ['command' => LintTranslationConventionsCommand::NAME, 'description' => LintTranslationConventionsCommand::DESCRIPTION]);
    }
}
