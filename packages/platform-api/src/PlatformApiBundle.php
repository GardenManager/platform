<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api;

use GardenManager\Platform\Api\Exception\ProblemException;
use GardenManager\Platform\Api\Health\HealthRouteLoader;
use GardenManager\Platform\Api\Health\LivenessController;
use GardenManager\Platform\Api\Health\ReadinessCheck;
use GardenManager\Platform\Api\Health\ReadinessController;
use GardenManager\Platform\Api\Http\ProblemDetailsListener;
use Psr\Log\LogLevel;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Messenger\Exception\ValidationFailedException;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerException;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * Renders every exception as an RFC 9457 problem and serves /health/live and /health/ready.
 * A service imports the health routes with the type "platform_api_health" and registers its ReadinessCheck services.
 */
final class PlatformApiBundle extends AbstractBundle
{
    public const string READINESS_CHECK_TAG = 'platform_api.readiness_check';

    /**
     * Statuses of exceptions that other libraries throw for a bad request, as API Platform maps them.
     */
    public const array DEFAULT_EXCEPTION_STATUS = [
        SerializerException::class => 400,
        'ApiPlatform\Metadata\Exception\InvalidArgumentException' => 400,
    ];

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->arrayNode('exception_status')
                    ->info('HTTP status of exceptions that are neither a ProblemException nor an HTTP exception, by class')
                    ->useAttributeAsKey('class')
                    ->normalizeKeys(false)
                    ->integerPrototype()->min(400)->max(599)->end()
                    ->defaultValue(self::DEFAULT_EXCEPTION_STATUS)
                ->end()
            ->end();
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('framework', ['exceptions' => [
            ProblemException::class => ['log_level' => LogLevel::WARNING],
            ValidationFailedException::class => ['log_level' => LogLevel::WARNING],
        ]]);
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->registerForAutoconfiguration(ReadinessCheck::class)->addTag(self::READINESS_CHECK_TAG);

        $services = $container->services();
        $services->set(ProblemDetailsListener::class)
            ->args(['%kernel.debug%', $config['exception_status'] ?? []])
            ->tag('kernel.event_listener', ['event' => 'kernel.exception', 'priority' => ProblemDetailsListener::PRIORITY]);
        $services->set(HealthRouteLoader::class)->tag('routing.loader');
        $services->set(LivenessController::class)->public()->tag('controller.service_arguments');
        $services->set(ReadinessController::class)
            ->args([tagged_iterator(self::READINESS_CHECK_TAG), service('logger')])
            ->public()
            ->tag('controller.service_arguments');
    }
}
