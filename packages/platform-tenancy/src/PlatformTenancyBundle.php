<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy;

use GardenManager\Platform\Api\Audit\TenantPaths;
use GardenManager\Platform\Api\OpenApi\ProblemSource;
use GardenManager\Platform\Tenancy\DependencyInjection\LogTenantPass;
use GardenManager\Platform\Tenancy\DependencyInjection\TenantMembershipPass;
use GardenManager\Platform\Tenancy\DependencyInjection\TenantStatusesPass;
use GardenManager\Platform\Tenancy\Http\TenantProblems;
use GardenManager\Platform\Tenancy\Http\TenantResolver;
use GardenManager\Platform\Tenancy\Http\TenantStatusGate;
use GardenManager\Platform\Tenancy\Log\ContextTenantId;
use GardenManager\Platform\Tenancy\Membership\TenantMembership;
use GardenManager\Platform\Tenancy\Routing\RouteClassifier;
use GardenManager\Platform\Tenancy\Routing\RouteTenancyTable;
use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use GardenManager\Platform\Tenancy\Status\InterimTenantStatuses;
use GardenManager\Platform\Tenancy\Status\MemberTenantStatuses;
use GardenManager\Platform\Tenancy\Status\StubTenantStatuses;
use GardenManager\Platform\Tenancy\Status\TenantStatuses;
use GardenManager\Platform\Tenancy\Status\UnknownTenantStatuses;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The TenantContext of a request or message, which TenantResolver fills from the route of every main request and
 * the log lines name. route_prefix is the path of the tenant-scoped routes, /v1/tenants/{tenantId} by default as in
 * the service APIs; tenant_less_routes and tenant_less_resources give the reasons of the tenant-less routes and API
 * Platform resource classes that no #[TenantLess] marks.
 *
 * The membership gate of TenantResolver lets a request into its tenant only when TenantMembership admits its principal,
 * which another bundle provides, such as PlatformAuthzBundle; membership_gate.enabled: false, with a reason, drops it. An
 * application that knows the members of its tenants aliases MemberTenantStatuses to its source, which tells a refused
 * member of a tenant that is not active its status.
 *
 * TenantStatusGate lets a request into its tenant only while TenantStatuses says the tenant is active. An application
 * aliases TenantStatuses to its source; only the dev and test environments default to StubTenantStatuses, and
 * UnknownTenantStatuses is there for a service without a source yet, as is InterimTenantStatuses, which takes every
 * tenant for active while INTERIM_ALL_TENANTS_ACTIVE is true. status_gate.enabled: false, with a reason, drops the gate.
 */
final class PlatformTenancyBundle extends AbstractBundle
{
    public const string API_ROUTE_PREFIX = '/v1/tenants/{tenantId}';
    public const array DEVELOPMENT_ENVIRONMENTS = ['dev', 'test'];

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
                ->append(self::gate('membership_gate', 'The gate that lets a request into its tenant only for a member of the tenant', 'A disabled membership gate needs a reason.'))
                ->append(self::gate('status_gate', 'The gate that lets a request into its tenant only while the tenant is active', 'A disabled status gate needs a reason.'))
            ->end();
    }

    private static function gate(string $name, string $info, string $withoutReason): ArrayNodeDefinition
    {
        $gate = new ArrayNodeDefinition($name);
        $gate
            ->info($info)
            ->canBeDisabled()
            ->children()
                ->scalarNode('reason')->info('Why the application has no gate; required when it is disabled')->defaultNull()->end()
            ->end()
            ->validate()
                ->ifTrue(static fn(array $gate): bool => false === ($gate['enabled'] ?? true) && self::isBlank($gate['reason'] ?? null))
                ->thenInvalid($withoutReason)
            ->end();

        return $gate;
    }

    private static function isBlank(mixed $reason): bool
    {
        return !is_string($reason) || '' === trim($reason);
    }

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new LogTenantPass());
        $container->addCompilerPass(new TenantStatusesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new TenantMembershipPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $services->set(TenantContext::class)->tag('kernel.reset', ['method' => 'reset']);
        $services->set(TenantRoutePrefix::class)->args([$config['route_prefix'] ?? self::API_ROUTE_PREFIX]);
        $services->alias(TenantPaths::class, TenantRoutePrefix::class);
        $services->set(RouteClassifier::class)->args([
            service(TenantRoutePrefix::class),
            $config['tenant_less_routes'] ?? [],
            $config['tenant_less_resources'] ?? [],
        ]);
        $services->set(RouteTenancyTable::class)
            ->args([service('router'), service(RouteClassifier::class), service('config_cache_factory'), '%kernel.cache_dir%'])
            ->tag('kernel.cache_warmer');
        $services->set(TenantResolver::class)
            ->args([
                service(TenantContext::class),
                service(RouteTenancyTable::class),
                service(TenantRoutePrefix::class),
                self::enabled($config['membership_gate'] ?? []) ? service(TenantMembership::class) : null,
                service(MemberTenantStatuses::class)->nullOnInvalid(),
            ])
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'priority' => TenantResolver::PRIORITY]);
        $services->set(TenantProblems::class)
            ->args([service(RouteTenancyTable::class), self::enabled($config['membership_gate'] ?? []), self::enabled($config['status_gate'] ?? [])])
            ->tag(ProblemSource::TAG);
        $services->set(ContextTenantId::class)->args([service(TenantContext::class)]);

        $services->set(UnknownTenantStatuses::class);
        $container->parameters()->set('env(' . InterimTenantStatuses::SETTING . ')', 'false');
        $services->set(InterimTenantStatuses::class)
            ->args(['%env(bool:' . InterimTenantStatuses::SETTING . ')%', service('logger')]);
        if (in_array($builder->getParameter('kernel.environment'), self::DEVELOPMENT_ENVIRONMENTS, true)) {
            $services->set(StubTenantStatuses::class)->args([service('logger')]);
            $services->alias(TenantStatuses::class, StubTenantStatuses::class);
        }
        if (self::enabled($config['status_gate'] ?? [])) {
            $services->set(TenantStatusGate::class)
                ->args([service(TenantContext::class), service(TenantStatuses::class)])
                ->tag('kernel.event_listener', ['event' => 'kernel.request', 'priority' => TenantStatusGate::PRIORITY]);
        }
    }

    private static function enabled(mixed $gate): bool
    {
        return !is_array($gate) || false !== ($gate['enabled'] ?? true);
    }
}
