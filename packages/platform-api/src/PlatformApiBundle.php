<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api;

use ApiPlatform\Metadata\Exception\InvalidArgumentException as ApiPlatformInvalidArgument;
use ApiPlatform\Validator\Exception\ConstraintViolationListAwareExceptionInterface;
use GardenManager\Platform\Api\Health\HealthRouteLoader;
use GardenManager\Platform\Api\Health\LivenessController;
use GardenManager\Platform\Api\Health\ReadinessCheck;
use GardenManager\Platform\Api\Health\ReadinessController;
use GardenManager\Platform\Api\Http\ProblemDetailsListener;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use GardenManager\Platform\Api\Idempotency\IdempotencyStore;
use Psr\Log\LogLevel;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Messenger\Exception\ValidationFailedException as MessageValidationFailed;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerException;
use Symfony\Component\Validator\Exception\ValidationFailedException as ValueValidationFailed;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * Renders every exception as an RFC 9457 problem and serves /health/live and /health/ready.
 * A service imports the health routes with the type "platform_api_health" and registers its ReadinessCheck services.
 * With idempotency enabled, a POST to a route whose defaults set IdempotencyKeys::ROUTE_DEFAULT honours its
 * Idempotency-Key, in the table idempotency_key of the connection and in the transaction of the request.
 * With PlatformTenancyBundle, the health routes and the routes and error resources of API Platform are tenant-less;
 * with PlatformPersistenceBundle, the health routes get no request transaction.
 */
final class PlatformApiBundle extends AbstractBundle
{
    public const string READINESS_CHECK_TAG = 'platform_api.readiness_check';
    public const int DEFAULT_IDEMPOTENCY_RETENTION = 86400;

    /**
     * Statuses of exceptions that other libraries throw for a bad request, as API Platform maps them.
     * An application's exception_status adds to them.
     */
    public const array DEFAULT_EXCEPTION_STATUS = [
        SerializerException::class => 400,
        ApiPlatformInvalidArgument::class => 400,
    ];

    /**
     * The routes of the health endpoints and of API Platform itself, which belong to no tenant.
     */
    public const array TENANT_LESS_ROUTES = [
        'platform_api_liveness' => 'The liveness check answers for the service.',
        'platform_api_readiness' => 'The readiness check answers for the service.',
        'api_doc' => 'The documentation of API Platform describes the API.',
        'api_genid' => 'The generated identifiers of API Platform are not resources.',
        'api_validation_errors' => 'The validation errors of API Platform describe a failed request.',
    ];

    /**
     * The health routes, which reach their dependencies themselves.
     */
    public const array ROUTES_WITHOUT_TRANSACTION = [
        'platform_api_liveness' => 'The liveness check depends on the process alone.',
        'platform_api_readiness' => 'The database check opens a transaction of its own.',
    ];

    /**
     * The error resources of API Platform, whose routes belong to no tenant.
     */
    public const array TENANT_LESS_RESOURCES = [
        \ApiPlatform\State\ApiResource\Error::class => 'The errors of API Platform describe a failed request.',
        \ApiPlatform\Validator\Exception\ValidationException::class => 'The validation errors of API Platform describe a failed request.',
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
                ->end()
                ->arrayNode('idempotency')
                    ->info('The Idempotency-Key of the POST routes whose defaults set IdempotencyKeys::ROUTE_DEFAULT; needs the table idempotency_key and a request transaction')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('connection')
                            ->info('The service id of the DBAL connection that holds the table, the one of the request transaction')
                            ->defaultValue('doctrine.dbal.default_connection')
                            ->cannotBeEmpty()
                        ->end()
                        ->integerNode('retention')
                            ->info('Seconds after which a key may be used again')
                            ->defaultValue(self::DEFAULT_IDEMPOTENCY_RETENTION)
                            ->min(1)
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $statuses = self::exceptionStatus([]);
        foreach ($builder->getExtensionConfig('platform_api') as $config) {
            $statuses = array_replace($statuses, self::exceptionStatus(is_array($config) ? $config['exception_status'] ?? [] : []));
        }
        $clientErrors = [MessageValidationFailed::class, ValueValidationFailed::class, ConstraintViolationListAwareExceptionInterface::class];
        foreach ($statuses as $class => $status) {
            if ($status < 500) {
                $clientErrors[] = $class;
            }
        }
        $builder->prependExtensionConfig('framework', ['exceptions' => array_fill_keys($clientErrors, ['log_level' => LogLevel::WARNING])]);
        if ($builder->hasExtension('platform_tenancy')) {
            $builder->prependExtensionConfig('platform_tenancy', [
                'tenant_less_routes' => self::TENANT_LESS_ROUTES,
                'tenant_less_resources' => self::TENANT_LESS_RESOURCES,
            ]);
        }
        if ($builder->hasExtension('platform_persistence')) {
            $builder->prependExtensionConfig('platform_persistence', ['routes_without_transaction' => self::ROUTES_WITHOUT_TRANSACTION]);
        }
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->registerForAutoconfiguration(ReadinessCheck::class)->addTag(self::READINESS_CHECK_TAG);

        $services = $container->services();
        $services->set(ProblemDetailsListener::class)
            ->args(['%kernel.debug%', self::exceptionStatus($config['exception_status'] ?? []), service('logger')])
            ->tag('kernel.event_listener', ['event' => 'kernel.exception', 'method' => 'onProblemException', 'priority' => ProblemDetailsListener::PROBLEM_EXCEPTION_PRIORITY])
            ->tag('kernel.event_listener', ['event' => 'kernel.exception', 'priority' => ProblemDetailsListener::PRIORITY]);
        $services->set(HealthRouteLoader::class)->tag('routing.loader');
        $idempotency = is_array($config['idempotency'] ?? null) ? $config['idempotency'] : [];
        if (true === ($idempotency['enabled'] ?? false)) {
            $services->set(IdempotencyStore::class)
                ->args([
                    service(is_string($idempotency['connection'] ?? null) ? $idempotency['connection'] : 'doctrine.dbal.default_connection'),
                    service('clock'),
                    $idempotency['retention'] ?? self::DEFAULT_IDEMPOTENCY_RETENTION,
                ]);
            $services->set(IdempotencyKeys::class)
                ->args([service(IdempotencyStore::class), service('security.untracked_token_storage')])
                ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'onRequest', 'priority' => IdempotencyKeys::REQUEST_PRIORITY])
                ->tag('kernel.event_listener', ['event' => 'kernel.response', 'method' => 'onResponse', 'priority' => IdempotencyKeys::RESPONSE_PRIORITY]);
        }
        $services->set(LivenessController::class)->public()->tag('controller.service_arguments');
        $services->set(ReadinessController::class)
            ->args([tagged_iterator(self::READINESS_CHECK_TAG), service('logger')])
            ->public()
            ->tag('controller.service_arguments');
    }

    /**
     * The default statuses with those an application configured on top.
     *
     * @return array<string, int>
     */
    private static function exceptionStatus(mixed $configured): array
    {
        $statuses = self::DEFAULT_EXCEPTION_STATUS;
        foreach (is_array($configured) ? $configured : [] as $class => $status) {
            if (is_string($class) && is_int($status)) {
                $statuses[$class] = $status;
            }
        }

        return $statuses;
    }
}
