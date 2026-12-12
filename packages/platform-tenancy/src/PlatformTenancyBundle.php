<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy;

use GardenManager\Platform\Tenancy\DependencyInjection\LogTenantPass;
use GardenManager\Platform\Tenancy\Http\TenantResolver;
use GardenManager\Platform\Tenancy\Log\ContextTenantId;
use GardenManager\Platform\Tenancy\Routing\RouteClassifier;
use GardenManager\Platform\Tenancy\Routing\RouteTenancyTable;
use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The TenantContext of a request or message, which TenantResolver fills from the route of every main request and
 * the log lines name. route_prefix is the path of the tenant-scoped routes, /v1/tenants/{tenantId} by default as in
 * the service APIs; tenant_less_routes and tenant_less_resources give the reasons of the tenant-less routes and API
 * Platform resource classes that no #[TenantLess] marks.
 */
final class PlatformTenancyBundle extends AbstractBundle
{
    public const string API_ROUTE_PREFIX = '/v1/tenants/{tenantId}';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('route_prefix')
                    ->info('The path of the tenant-scoped routes; its last segment is the variable that holds the tenant')
                    ->defaultValue(self::API_ROUTE_PREFIX)
                    ->validate()
                        ->ifTrue(static fn(mixed $path): bool => !is_string($path) || !TenantRoutePrefix::isValid($path))
                        ->thenInvalid('%s is no tenant route prefix such as /v1/tenants/{tenantId}.')
                    ->end()
                ->end()
                ->arrayNode('tenant_less_routes')
                    ->info('Reasons by route name of the tenant-less routes that no #[TenantLess] marks, such as those of other bundles')
                    ->useAttributeAsKey('route')
                    ->normalizeKeys(false)
                    ->scalarPrototype()
                        ->validate()->ifTrue(self::isBlank(...))->thenInvalid('A tenant-less route needs a reason, not %s.')->end()
                    ->end()
                ->end()
                ->arrayNode('tenant_less_resources')
                    ->info('Reasons by class of the tenant-less API Platform resources that no #[TenantLess] marks, such as those of API Platform itself')
                    ->useAttributeAsKey('class')
                    ->normalizeKeys(false)
                    ->scalarPrototype()
                        ->validate()->ifTrue(self::isBlank(...))->thenInvalid('A tenant-less resource needs a reason, not %s.')->end()
                    ->end()
                ->end()
            ->end();
    }

    private static function isBlank(mixed $reason): bool
    {
        return !is_string($reason) || '' === trim($reason);
    }

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new LogTenantPass());
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $services->set(TenantContext::class)->tag('kernel.reset', ['method' => 'reset']);
        $services->set(TenantRoutePrefix::class)->args([$config['route_prefix'] ?? self::API_ROUTE_PREFIX]);
        $services->set(RouteClassifier::class)->args([
            service(TenantRoutePrefix::class),
            $config['tenant_less_routes'] ?? [],
            $config['tenant_less_resources'] ?? [],
        ]);
        $services->set(RouteTenancyTable::class)
            ->args([service('router'), service(RouteClassifier::class), service('config_cache_factory'), '%kernel.cache_dir%'])
            ->tag('kernel.cache_warmer');
        $services->set(TenantResolver::class)
            ->args([service(TenantContext::class), service(RouteTenancyTable::class), service(TenantRoutePrefix::class)])
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'priority' => TenantResolver::PRIORITY]);
        $services->set(ContextTenantId::class)->args([service(TenantContext::class)]);
    }
}
