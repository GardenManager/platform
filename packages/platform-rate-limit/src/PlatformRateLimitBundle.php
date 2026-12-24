<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit;

use GardenManager\Platform\Api\OpenApi\ProblemSource;
use GardenManager\Platform\RateLimit\OpenApi\RateLimitProblems;
use LogicException;
use Psr\Log\LogLevel;
use Redis;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The limiters of an application, counted in Valkey through its Redis service, so that every instance shares them.
 *
 * A limiter with routes counts the requests of each by the address of the client or by the principal, and refuses one
 * over the limit with RateLimitExceeded. The service LIMIT_PREFIX<name> is its RequestLimit, for a request that no route
 * tells, and FACTORY_PREFIX<name> its RateLimiterFactoryInterface, for anything that is not a request.
 */
final class PlatformRateLimitBundle extends AbstractBundle
{
    public const string FACTORY_PREFIX = 'platform_rate_limit.factory.';
    public const string LIMIT_PREFIX = 'platform_rate_limit.limit.';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('key_prefix')
                    ->info('What the keys of the application in Valkey start with, such as web:limit:')
                    ->isRequired()
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('limiters')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->arrayPrototype()
                        ->children()
                            ->integerNode('limit')
                                ->info('What a window lets pass, at least 1')
                                ->isRequired()
                            ->end()
                            ->integerNode('seconds')
                                ->info('The length of a window')
                                ->defaultValue(60)
                            ->end()
                            ->enumNode('by')
                                ->info('Whose requests count together; without it the limiter is a factory only')
                                ->values([null, ...array_column(LimitedBy::cases(), 'value')])
                                ->defaultNull()
                            ->end()
                            ->enumNode('without_valkey')
                                ->info('What happens to a request that Valkey does not count')
                                ->values([null, ...array_column(WithoutValkey::cases(), 'value')])
                                ->defaultNull()
                            ->end()
                            ->arrayNode('routes')
                                ->info('The names of the routes whose requests it counts')
                                ->scalarPrototype()->cannotBeEmpty()->end()
                            ->end()
                        ->end()
                        ->validate()
                            ->ifTrue(static fn(array $limiter): bool => isset($limiter['by']) !== isset($limiter['without_valkey']))
                            ->thenInvalid('A limiter of requests needs both "by" and "without_valkey": %s')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn(array $limiter): bool => !isset($limiter['by']) && [] !== ($limiter['routes'] ?? []))
                            ->thenInvalid('A limiter with routes needs "by": %s')
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        // RequestLimit logs the first refusal of a window.
        $builder->prependExtensionConfig('framework', ['exceptions' => [RateLimitExceeded::class => ['log_level' => LogLevel::DEBUG]]]);
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $prefix = is_string($config['key_prefix'] ?? null) ? $config['key_prefix'] : '';
        $services = $container->services();
        $services->set(RateLimitMetrics::class);
        $limits = [];
        $withoutValkey = [];
        foreach (is_array($config['limiters'] ?? null) ? $config['limiters'] : [] as $name => $limiter) {
            if (!is_array($limiter)) {
                continue;
            }
            $services->set(self::FACTORY_PREFIX . $name, ValkeyWindowFactory::class)
                ->args([service(Redis::class), service('clock'), $prefix . $name . ':', $limiter['limit'] ?? 0, $limiter['seconds'] ?? 0]);
            $by = is_string($limiter['by'] ?? null) ? LimitedBy::from($limiter['by']) : null;
            $outage = is_string($limiter['without_valkey'] ?? null) ? WithoutValkey::from($limiter['without_valkey']) : null;
            if (null === $by || null === $outage) {
                continue;
            }
            $services->set(self::LIMIT_PREFIX . $name, RequestLimit::class)
                ->args([
                    (string) $name,
                    $by,
                    $outage,
                    service(self::FACTORY_PREFIX . $name),
                    service(RateLimitMetrics::class),
                    service('logger'),
                    service('security.token_storage')->nullOnInvalid(),
                ]);
            foreach (is_array($limiter['routes'] ?? null) ? array_filter($limiter['routes'], is_string(...)) : [] as $route) {
                if (isset($limits[$route])) {
                    throw new LogicException(sprintf('Two limiters count the route "%s".', $route));
                }
                $limits[$route] = service(self::LIMIT_PREFIX . $name);
                $withoutValkey[$route] = $outage->value;
            }
        }
        $services->set(RequestLimits::class)
            ->args([$limits])
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'beforeFirewall', 'priority' => RequestLimits::BEFORE_FIREWALL])
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'afterFirewall', 'priority' => RequestLimits::AFTER_FIREWALL]);
        $services->set(RateLimitProblems::class)->args([$withoutValkey])->tag(ProblemSource::TAG);
    }
}
