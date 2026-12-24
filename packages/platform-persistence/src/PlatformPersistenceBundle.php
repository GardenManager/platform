<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence;

use GardenManager\Platform\Observability\Log\PrincipalIdSource;
use GardenManager\Platform\Persistence\Console\CommandsOutsideTransaction;
use GardenManager\Platform\Persistence\Dbal\TenantTransactionMiddleware;
use GardenManager\Platform\Persistence\Dbal\TransactionGuard;
use GardenManager\Platform\Persistence\DependencyInjection\SystemConnectionPass;
use GardenManager\Platform\Persistence\DependencyInjection\TenantConnectionPass;
use GardenManager\Platform\Persistence\Http\RequestTransaction;
use GardenManager\Platform\Persistence\Http\WritableReads;
use GardenManager\Platform\Persistence\System\SystemConnection;
use GardenManager\Platform\Persistence\System\SystemConnectionFactory;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * The tenant transaction of every request on tenant_connection, a Doctrine connection of the app role: right after
 * BEGIN it makes app.tenant_id, app.principal_id and the other TransactionSetting services, and it refuses every
 * statement outside a transaction, but in the commands of commands_outside_transaction. routes_without_transaction get
 * no request transaction. With system_connection.url, SystemConnection is the connection of the system role, which no
 * request handler may reach.
 */
final class PlatformPersistenceBundle extends AbstractBundle
{
    public const string TRANSACTION_SETTING_TAG = 'platform_persistence.transaction_setting';
    /**
     * The id of the TransactionGuard, which is not its class, so that no service gets it by autowiring.
     */
    public const string TRANSACTION_GUARD = 'platform_persistence.transaction_guard';

    /**
     * The schema tools, which run as the owner role and manage their transactions themselves.
     */
    public const array SCHEMA_COMMANDS = [
        'doctrine:database:*' => 'Creates and drops databases, which no transaction can.',
        'doctrine:schema:*' => 'Reads and changes the schema as the owner role.',
        'doctrine:migrations:*' => 'Migrates as the owner role and manages its own transactions.',
    ];

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('tenant_connection')
                    ->info('The Doctrine connection of the app role, whose statements run in the tenant transaction')
                    ->defaultValue('default')
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('routes_without_transaction')
                    ->info('Reasons by route name of the routes that get no request transaction, such as the liveness check')
                    ->useAttributeAsKey('route')
                    ->normalizeKeys(false)
                    ->scalarPrototype()
                        ->validate()->ifTrue(self::isBlank(...))->thenInvalid('A route without a transaction needs a reason, not %s.')->end()
                    ->end()
                ->end()
                ->arrayNode('commands_outside_transaction')
                    ->info('Reasons by command name, or name prefix ending in *, of the commands that may run statements outside a transaction, besides the schema tools')
                    ->useAttributeAsKey('command')
                    ->normalizeKeys(false)
                    ->scalarPrototype()
                        ->validate()->ifTrue(self::isBlank(...))->thenInvalid('A command outside a transaction needs a reason, not %s.')->end()
                    ->end()
                ->end()
                ->arrayNode('system_connection')
                    ->info('The connection of the system role, for the jobs that are cross-tenant by design')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('url')->isRequired()->cannotBeEmpty()->end()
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
        $container->addCompilerPass(new TenantConnectionPass());
        $container->addCompilerPass(new SystemConnectionPass(), PassConfig::TYPE_BEFORE_REMOVING);
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->registerForAutoconfiguration(TransactionSetting::class)->addTag(self::TRANSACTION_SETTING_TAG);
        $connection = is_string($config['tenant_connection'] ?? null) ? $config['tenant_connection'] : 'default';
        $builder->setParameter('platform_persistence.tenant_connection', $connection);
        $commands = is_array($config['commands_outside_transaction'] ?? null) ? $config['commands_outside_transaction'] : [];

        $services = $container->services();
        $services->alias('platform_persistence.tenant_connection', sprintf('doctrine.dbal.%s_connection', $connection));
        $services->set(TenantIdSetting::class)->args([service(TenantContext::class)])->tag(self::TRANSACTION_SETTING_TAG);
        $services->set(PrincipalIdSetting::class)->args([service(PrincipalIdSource::class)->nullOnInvalid()])->tag(self::TRANSACTION_SETTING_TAG);
        $services->set(self::TRANSACTION_GUARD, TransactionGuard::class);
        $services->set(TenantTransactionMiddleware::class)
            ->args([tagged_iterator(self::TRANSACTION_SETTING_TAG), service(self::TRANSACTION_GUARD)])
            ->tag('doctrine.middleware', ['connection' => $connection]);
        $services->set(TenantTransaction::class)
            ->args([service(sprintf('doctrine.dbal.%s_connection', $connection)), service('logger')])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->set(RequestTransaction::class)
            ->args([service(TenantTransaction::class), $config['routes_without_transaction'] ?? [], service('logger'), service(WritableReads::class)->nullOnInvalid()])
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'begin', 'priority' => RequestTransaction::BEGIN_PRIORITY])
            ->tag('kernel.event_listener', ['event' => 'kernel.response', 'method' => 'commit', 'priority' => RequestTransaction::COMMIT_PRIORITY])
            ->tag('kernel.event_listener', ['event' => 'kernel.exception', 'method' => 'rollBack', 'priority' => RequestTransaction::ROLLBACK_PRIORITY])
            ->tag('kernel.event_listener', ['event' => 'kernel.terminate', 'method' => 'end']);
        $services->set(CommandsOutsideTransaction::class)
            ->args([service(self::TRANSACTION_GUARD), self::SCHEMA_COMMANDS + $commands])
            ->tag('kernel.event_listener', ['event' => 'console.command']);

        $system = $config['system_connection'] ?? [];
        if (is_array($system) && true === ($system['enabled'] ?? false)) {
            $services->set(SystemConnection::class)
                ->factory(SystemConnectionFactory::create(...))
                ->args([$system['url'] ?? ''])
                ->tag('kernel.reset', ['method' => 'close', 'on_shutdown' => 'only']);
        }
    }
}
