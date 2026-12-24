<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security;

use GardenManager\Platform\Api\OpenApi\ProblemSource;
use GardenManager\Platform\Security\AccessToken\ApiUserProvider;
use GardenManager\Platform\Security\AccessToken\ConfiguredAccessTokenHandler;
use GardenManager\Platform\Security\Http\AuthenticationProblems;
use GardenManager\Platform\Security\Http\BearerChallenge;
use GardenManager\Platform\Security\Oidc\OidcSettings;
use GardenManager\Platform\Security\ServiceToken\ClientCredentialsGrant;
use GardenManager\Platform\Security\ServiceToken\ServiceAccessTokens;
use GardenManager\Platform\Security\ServiceToken\ServiceClient;
use GardenManager\Platform\Security\ServiceToken\ServiceTokenStore;
use Redis;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\RedisStore;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The authentication of a service API from the settings of ADR-020 and CELL_NAMESPACE, for its security.yaml:
 * ConfiguredAccessTokenHandler as the token handler of access_token, ApiUserProvider as the user provider, and
 * BearerChallenge as the entry point and the failure handler. Needs SecurityBundle and the HTTP client of the framework.
 *
 * With `service_client`, ServiceAccessTokens is the access token of the service itself, from OIDC_SERVICE_CLIENT_ID,
 * OIDC_SERVICE_CLIENT_SECRET and OIDC_SERVICE_AUDIENCE, for the scoped client of an API that the service calls. It needs
 * the Redis service of the application.
 */
final class PlatformSecurityBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->booleanNode('service_client')
                    ->info('Whether the service gets access tokens of its own with the client credentials grant')
                    ->defaultFalse()
                ->end()
            ->end();
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $services->set(PrincipalIdFactory::class)->args(['%env(CELL_NAMESPACE)%']);
        $services->set(OidcSettings::class)
            ->factory([OidcSettings::class, 'fromEnvironment'])
            ->args([
                '%env(OIDC_DISCOVERY_URL)%',
                '%env(OIDC_ISSUER)%',
                '%env(OIDC_AUDIENCES)%',
                '%env(OIDC_SUBJECT_CLAIM)%',
                '%env(OIDC_ACCESS_TOKEN_HANDLER)%',
                '%env(OIDC_SERVICE_CLIENTS)%',
            ]);
        $services->set(ConfiguredAccessTokenHandler::class)
            ->args([
                service(OidcSettings::class),
                service('http_client'),
                service('cache.security.discovery'),
                service('clock')->nullOnInvalid(),
                service('logger'),
            ])
            ->tag('kernel.reset', ['method' => 'reset'])
            ->tag('monolog.logger', ['channel' => 'security']);
        $services->set(ApiUserProvider::class)->args([service(PrincipalIdFactory::class)]);
        $services->set(AuthenticationProblems::class)->tag(ProblemSource::TAG);
        $services->set(BearerChallenge::class)
            ->args([service('logger')])
            ->tag('monolog.logger', ['channel' => 'security']);
        if (true === ($config['service_client'] ?? false)) {
            $this->loadServiceClient($services);
        }
    }

    private function loadServiceClient(ServicesConfigurator $services): void
    {
        $services->set(ServiceClient::class)
            ->factory([ServiceClient::class, 'fromEnvironment'])
            ->args(['%env(OIDC_SERVICE_CLIENT_ID)%', '%env(OIDC_SERVICE_CLIENT_SECRET)%', '%env(OIDC_SERVICE_AUDIENCE)%']);
        $services->set(ClientCredentialsGrant::class)
            ->args([service(ServiceClient::class), service(OidcSettings::class), service('http_client'), service('cache.security.discovery'), service('clock')])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->set(ServiceTokenStore::class)->args([service(Redis::class), service(ServiceClient::class), service(OidcSettings::class), service('clock')]);
        $services->set(ServiceAccessTokens::class)
            ->args([
                service(ServiceClient::class),
                service(ClientCredentialsGrant::class),
                service(ServiceTokenStore::class),
                inline_service(LockFactory::class)->args([inline_service(RedisStore::class)->args([service(Redis::class)])]),
                service('clock'),
                service('logger'),
            ])
            ->tag('monolog.logger', ['channel' => 'security']);
    }
}
