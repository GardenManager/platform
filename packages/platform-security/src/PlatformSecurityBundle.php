<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security;

use GardenManager\Platform\Api\OpenApi\ProblemSource;
use GardenManager\Platform\Security\AccessToken\ApiUserProvider;
use GardenManager\Platform\Security\AccessToken\ConfiguredAccessTokenHandler;
use GardenManager\Platform\Security\Http\AuthenticationProblems;
use GardenManager\Platform\Security\Http\BearerChallenge;
use GardenManager\Platform\Security\Oidc\OidcSettings;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The authentication of a service API from the settings of ADR-020 and CELL_NAMESPACE, for its security.yaml:
 * ConfiguredAccessTokenHandler as the token handler of access_token, ApiUserProvider as the user provider, and
 * BearerChallenge as the entry point and the failure handler. Needs SecurityBundle and the HTTP client of the framework.
 */
final class PlatformSecurityBundle extends AbstractBundle
{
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
    }
}
