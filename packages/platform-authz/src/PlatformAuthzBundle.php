<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz;

use GardenManager\Platform\Api\OpenApi\ProblemSource;
use GardenManager\Platform\Authz\Checker\CheckMemo;
use GardenManager\Platform\Authz\Checker\CheckMetrics;
use GardenManager\Platform\Authz\Checker\ConsistencyPolicy;
use GardenManager\Platform\Authz\Checker\OpenFgaPermissionChecker;
use GardenManager\Platform\Authz\Checker\PermissionCheckProblems;
use GardenManager\Platform\Authz\Checker\PrincipalActivity;
use GardenManager\Platform\Authz\Checker\RecentAuthorizationWrites;
use GardenManager\Platform\Authz\Checker\ValkeyPrincipalActivity;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Authz\Exception\PermissionCheckFailed;
use GardenManager\Platform\Authz\Exception\PermissionCheckUnavailable;
use GardenManager\Platform\Authz\Membership\CheckedTenantMembership;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\OpenApi\OperationMessages;
use GardenManager\Platform\Tenancy\Membership\TenantMembership;
use GardenManager\Platform\Tenancy\Routing\RouteTenancyTable;
use GardenManager\Platform\Tenancy\TenantContext;
use OpenTelemetry\API\Globals;
use Psr\Log\LogLevel;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

/**
 * Wires one OpenFgaClient per worker, which keeps its connections, with the settings of OPENFGA_API_URL,
 * OPENFGA_STORE_ID, OPENFGA_MODEL_ID and, for a server that asks for a key, OPENFGA_API_TOKEN read at its first call,
 * and OpenFgaPermissionChecker, which an application aliases PermissionChecker to. The checker remembers its answers
 * until kernel.reset and keeps the activity of each principal in Valkey through the application's Redis service, and
 * TupleStore, through which an application keeps the tuples of its types in step with its data. A check or a write that
 * OpenFGA cannot answer is a 503 problem.
 *
 * TenantMembership of platform-tenancy is CheckedTenantMembership: the membership gate asks the PermissionChecker for
 * the relation can_view_tenant of the tenant.
 */
final class PlatformAuthzBundle extends AbstractBundle
{
    public const string HTTP_CLIENT = 'platform_authz.http_client';

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if ($builder->hasExtension('platform_api')) {
            $builder->prependExtensionConfig('platform_api', ['exception_status' => [
                PermissionCheckUnavailable::class => 503,
                OpenFgaUnavailable::class => 503,
            ]]);
        }
        // The checker logged the failure with its check.
        $builder->prependExtensionConfig('framework', ['exceptions' => [
            PermissionCheckUnavailable::class => ['log_level' => LogLevel::DEBUG],
            PermissionCheckFailed::class => ['log_level' => LogLevel::DEBUG],
        ]]);
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $services->set(self::HTTP_CLIENT, HttpClientInterface::class)->factory(HttpClient::create(...));
        $services->set(OpenFgaSettings::class)
            ->args(['%env(OPENFGA_API_URL)%', '%env(OPENFGA_STORE_ID)%', '%env(OPENFGA_MODEL_ID)%'])
            ->arg('$apiToken', '%env(default::OPENFGA_API_TOKEN)%');
        $services->set(OpenFgaClient::class)->args([service(self::HTTP_CLIENT), service(OpenFgaSettings::class)]);
        $services->set(CheckMemo::class)->tag('kernel.reset', ['method' => 'reset']);
        $services->set(ValkeyPrincipalActivity::class)->args([service('Redis')]);
        $services->alias(PrincipalActivity::class, ValkeyPrincipalActivity::class);
        $services->set(ConsistencyPolicy::class)
            ->args([service(PrincipalActivity::class), service(TenantContext::class), service('clock'), service('logger')])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->set(CheckMetrics::class)->args([inline_service()->factory([Globals::class, 'meterProvider'])]);
        $services->set(OpenFgaPermissionChecker::class)->args([
            service_closure(OpenFgaClient::class),
            service(CheckMemo::class),
            service(ConsistencyPolicy::class),
            service(CheckMetrics::class),
            service('logger'),
        ]);
        $services->set(PermissionCheckProblems::class)
            ->args([service(RouteTenancyTable::class), service(OperationMessages::class)])
            ->tag(ProblemSource::TAG);
        $services->set(RecentAuthorizationWrites::class)->args([service(ConsistencyPolicy::class), service(CheckMemo::class)]);
        $services->set(TupleStore::class)->args([service_closure(OpenFgaClient::class), service(RecentAuthorizationWrites::class)]);
        $services->set(CheckedTenantMembership::class)->args([service(CurrentPrincipal::class), service(PermissionChecker::class)]);
        $services->alias(TenantMembership::class, CheckedTenantMembership::class);
    }
}
