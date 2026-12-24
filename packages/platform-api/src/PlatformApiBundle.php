<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api;

use ApiPlatform\Metadata\Exception\InvalidArgumentException as ApiPlatformInvalidArgument;
use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ConstraintViolationListAwareExceptionInterface;
use GardenManager\Platform\Api\Audit\ReadReportProcessor;
use GardenManager\Platform\Api\Audit\RouteAuditClassifier;
use GardenManager\Platform\Api\Audit\RouteAuditGuard;
use GardenManager\Platform\Api\Audit\RouteAuditTable;
use GardenManager\Platform\Api\Audit\TenantPaths;
use GardenManager\Platform\Api\Concurrency\ConditionalRequests;
use GardenManager\Platform\Api\Concurrency\EntityTagProcessor;
use GardenManager\Platform\Api\Concurrency\ExpectedVersion;
use GardenManager\Platform\Api\Health\HealthRouteLoader;
use GardenManager\Platform\Api\Health\LivenessController;
use GardenManager\Platform\Api\Health\ReadinessCheck;
use GardenManager\Platform\Api\Health\ReadinessController;
use GardenManager\Platform\Api\Http\ProblemDetailsListener;
use GardenManager\Platform\Api\Http\ResponseHeaders;
use GardenManager\Platform\Api\Idempotency\ExpiredKeys;
use GardenManager\Platform\Api\Idempotency\IdempotencyKeys;
use GardenManager\Platform\Api\Idempotency\IdempotencyStore;
use GardenManager\Platform\Api\Idempotency\KeyedRoutes;
use GardenManager\Platform\Api\Idempotency\KeyOwner;
use GardenManager\Platform\Api\Idempotency\PurgeExpiredKeysCommand;
use GardenManager\Platform\Api\Idempotency\RecordedAnswers;
use GardenManager\Platform\Api\OpenApi\ApiOperations;
use GardenManager\Platform\Api\OpenApi\OperationProblems;
use GardenManager\Platform\Api\OpenApi\ProblemResponsesOpenApiFactory;
use GardenManager\Platform\Api\OpenApi\ProblemSource;
use GardenManager\Platform\Api\OpenApi\RequestProblems;
use GardenManager\Platform\Api\OpenApi\ValidatedClasses;
use GardenManager\Platform\Api\OpenApi\WriteHeadersOpenApiFactory;
use GardenManager\Platform\Api\Testing\UndeclaredProblemListener;
use Psr\Log\LogLevel;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\Messenger\Exception\ValidationFailedException as MessageValidationFailed;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerException;
use Symfony\Component\Validator\Exception\ValidationFailedException as ValueValidationFailed;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * Renders every exception as an RFC 9457 problem and serves /health/live and /health/ready. No answer may be sniffed or
 * stored. With API Platform it
 * documents the problems of every operation, which its services tagged ProblemSource::TAG derive.
 * A service imports the health routes with the type "platform_api_health" and registers its ReadinessCheck services.
 * With idempotency enabled, every POST but those of routes_without_idempotency_key needs an Idempotency-Key, which it
 * claims in the table idempotency_key of the connection and in the transaction of the request; with a system_connection,
 * the command idempotency:purge deletes the expired keys. Every PATCH needs an If-Match.
 * Every route has an audit classification, #[RouteAudit] or the extra property "audit" of its operation, or a reason in
 * route_audit not to have one; a request of a route without either is a 500.
 * With PlatformTenancyBundle, the health routes and the routes and error resources of API Platform are tenant-less;
 * with PlatformPersistenceBundle, the health routes get no request transaction.
 */
final class PlatformApiBundle extends AbstractBundle
{
    public const string READINESS_CHECK_TAG = 'platform_api.readiness_check';
    public const int DEFAULT_IDEMPOTENCY_RETENTION = 86400;
    public const int DEFAULT_IDEMPOTENCY_LOCK_TIMEOUT = 3000;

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

    /**
     * Why no route of the health endpoints and of API Platform itself is audited.
     */
    public const array NOT_AUDITED_ROUTES = [
        'platform_api_liveness' => 'The liveness check reads no data.',
        'platform_api_readiness' => 'The readiness check reads no data.',
        'api_doc' => 'The documentation of API Platform describes the API.',
        'api_genid' => 'The generated identifiers of API Platform are not resources.',
        'api_validation_errors' => 'The validation errors of API Platform describe a failed request.',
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
                ->arrayNode('routes_without_idempotency_key')
                    ->info('Reasons by route name of the POST routes that take no Idempotency-Key, such as one whose repetition changes nothing')
                    ->useAttributeAsKey('route')
                    ->normalizeKeys(false)
                    ->scalarPrototype()
                        ->validate()->ifTrue(self::isBlank(...))->thenInvalid('A POST without an idempotency key needs a reason, not %s.')->end()
                    ->end()
                ->end()
                ->arrayNode('route_audit')
                    ->info('The routes that are not audited and declare no classification themselves, each with a reason')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('not_audited_routes')
                            ->info('Reasons by route name')
                            ->useAttributeAsKey('route')
                            ->normalizeKeys(false)
                            ->scalarPrototype()
                                ->validate()->ifTrue(self::isBlank(...))->thenInvalid('A route that is not audited needs a reason, not %s.')->end()
                            ->end()
                        ->end()
                        ->arrayNode('not_audited_resources')
                            ->info('Reasons by class of an API Platform resource')
                            ->useAttributeAsKey('class')
                            ->normalizeKeys(false)
                            ->scalarPrototype()
                                ->validate()->ifTrue(self::isBlank(...))->thenInvalid('A resource that is not audited needs a reason, not %s.')->end()
                            ->end()
                        ->end()
                        ->booleanNode('records_reads')
                            ->info('Whether the application records its reads, which PlatformAuditBundle sets')
                            ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('idempotency')
                    ->info('The Idempotency-Key of the POST routes; needs the table idempotency_key and a request transaction')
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
                        ->integerNode('lock_timeout')
                            ->info('Milliseconds that a request waits for another one with the same key before it is a 409 problem')
                            ->defaultValue(self::DEFAULT_IDEMPOTENCY_LOCK_TIMEOUT)
                            ->min(1)
                        ->end()
                        ->scalarNode('system_connection')
                            ->info('The service id of the DBAL connection that sees the keys of every tenant, for idempotency:purge; without one there is no such command')
                            ->defaultNull()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private static function isBlank(mixed $reason): bool
    {
        return !is_string($reason) || '' === trim($reason);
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
        $builder->registerForAutoconfiguration(ProblemSource::class)->addTag(ProblemSource::TAG);

        $services = $container->services();
        $services->set(ProblemDetailsListener::class)
            ->args(['%kernel.debug%', self::exceptionStatus($config['exception_status'] ?? []), service('logger')])
            ->tag('kernel.event_listener', ['event' => 'kernel.exception', 'method' => 'onProblemException', 'priority' => ProblemDetailsListener::PROBLEM_EXCEPTION_PRIORITY])
            ->tag('kernel.event_listener', ['event' => 'kernel.exception', 'priority' => ProblemDetailsListener::PRIORITY]);
        $services->set(ResponseHeaders::class)
            ->tag('kernel.event_listener', ['event' => 'kernel.response', 'priority' => ResponseHeaders::PRIORITY]);
        $services->set(HealthRouteLoader::class)->tag('routing.loader');
        $this->classifyRoutes(is_array($config['route_audit'] ?? null) ? $config['route_audit'] : [], $services);
        $services->set(KeyedRoutes::class)->args([$config['routes_without_idempotency_key'] ?? []]);
        $services->set(ExpectedVersion::class)->args([service('request_stack')]);
        $services->set(ConditionalRequests::class)
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'onRequest', 'priority' => ConditionalRequests::REQUEST_PRIORITY])
            ->tag('kernel.event_listener', ['event' => 'kernel.response', 'method' => 'onResponse', 'priority' => ConditionalRequests::RESPONSE_PRIORITY]);
        if (interface_exists(ProcessorInterface::class)) {
            $services->set(EntityTagProcessor::class)
                ->decorate('api_platform.state_processor.respond', invalidBehavior: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
                ->args([service('.inner')]);
            $services->set(ReadReportProcessor::class)
                ->decorate('api_platform.state_processor.respond', invalidBehavior: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
                ->args([service('.inner')]);
        }
        if (interface_exists(OpenApiFactoryInterface::class)) {
            $services->set(WriteHeadersOpenApiFactory::class)
                ->decorate('api_platform.openapi.factory', invalidBehavior: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
                ->args([service('.inner'), service('router'), service(KeyedRoutes::class)]);
        }
        $bundles = $builder->getParameter('kernel.bundles');
        if (is_array($bundles) && isset($bundles['ApiPlatformBundle'])) {
            $this->documentProblems($services, 'test' === $builder->getParameter('kernel.environment'));
        }
        $idempotency = is_array($config['idempotency'] ?? null) ? $config['idempotency'] : [];
        if (true === ($idempotency['enabled'] ?? false)) {
            $connection = service(is_string($idempotency['connection'] ?? null) ? $idempotency['connection'] : 'doctrine.dbal.default_connection');
            $retention = $idempotency['retention'] ?? self::DEFAULT_IDEMPOTENCY_RETENTION;
            $services->set(IdempotencyStore::class)
                ->args([$connection, service('clock'), $retention, $idempotency['lock_timeout'] ?? self::DEFAULT_IDEMPOTENCY_LOCK_TIMEOUT]);
            $services->set(RecordedAnswers::class)->args([$connection]);
            if (is_string($idempotency['system_connection'] ?? null)) {
                $services->set(ExpiredKeys::class)->args([service($idempotency['system_connection']), service('clock'), $retention]);
                $services->set(PurgeExpiredKeysCommand::class)
                    ->args([service(ExpiredKeys::class), service('logger')])
                    ->tag('console.command', ['command' => PurgeExpiredKeysCommand::NAME, 'description' => PurgeExpiredKeysCommand::DESCRIPTION]);
            }
            $services->set(IdempotencyKeys::class)
                ->args([service(IdempotencyStore::class), service(KeyOwner::class), service(KeyedRoutes::class)])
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
     * @param array<array-key, mixed> $config
     */
    private function classifyRoutes(array $config, ServicesConfigurator $services): void
    {
        $services->set(RouteAuditClassifier::class)->args([
            array_replace(self::NOT_AUDITED_ROUTES, is_array($config['not_audited_routes'] ?? null) ? $config['not_audited_routes'] : []),
            array_replace(self::TENANT_LESS_RESOURCES, is_array($config['not_audited_resources'] ?? null) ? $config['not_audited_resources'] : []),
            null,
            true === ($config['records_reads'] ?? false),
            service('api_platform.metadata.resource.metadata_collection_factory')->nullOnInvalid(),
            service(TenantPaths::class)->nullOnInvalid(),
        ]);
        $services->set(RouteAuditTable::class)
            ->args([service('router'), service(RouteAuditClassifier::class), service('config_cache_factory'), '%kernel.cache_dir%'])
            ->tag('kernel.cache_warmer');
        $services->set(RouteAuditGuard::class)
            ->args([service(RouteAuditTable::class)])
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'priority' => RouteAuditGuard::PRIORITY]);
    }

    /**
     * The problems of the API Platform operations: their responses in the OpenAPI document, and in the test environment
     * the check of every answer against them.
     */
    private function documentProblems(ServicesConfigurator $services, bool $checked): void
    {
        $services->set(ApiOperations::class)->args([service('router'), service('api_platform.metadata.resource.metadata_collection_factory')]);
        $services->set(ValidatedClasses::class)->args([service('validator')->nullOnInvalid()]);
        $services->set(RequestProblems::class)->args([service(KeyedRoutes::class), service(ValidatedClasses::class)])->tag(ProblemSource::TAG);
        $services->set(OperationProblems::class)->args([tagged_iterator(ProblemSource::TAG)]);
        $services->set(ProblemResponsesOpenApiFactory::class)
            ->decorate('api_platform.openapi.factory')
            ->args([service('.inner'), service(ApiOperations::class), service(OperationProblems::class)]);
        if ($checked) {
            $services->set(UndeclaredProblemListener::class)
                ->args([service(ApiOperations::class), service(OperationProblems::class)])
                ->tag('kernel.event_listener', ['event' => 'kernel.terminate', 'priority' => UndeclaredProblemListener::PRIORITY]);
        }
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
