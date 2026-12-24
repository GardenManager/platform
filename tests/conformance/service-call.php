<?php

declare(strict_types=1);

// Calls the APIs as a service without a user, for the conformance check: a kernel that is wired as a service that calls
// another one is, with the token source of platform-security and the bearer client of platform-api-client, both from the
// dependencies of audit.

use GardenManager\Platform\ApiClient\Http\BearerTokenHttpClient;
use GardenManager\Platform\Security\PlatformSecurityBundle;
use GardenManager\Platform\Security\ServiceToken\ServiceAccessTokens;
use GardenManager\Platform\Security\ServiceToken\ServiceTokenStore;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The access token the service has or gets; $valkey deletes the one that an earlier run left.
 */
function serviceToken(ServiceCredentials $credentials, ?Redis $valkey = null): string
{
    $container = callingService($credentials);
    if ($valkey !== null) {
        $store = $container->get('conformance.store');
        expect($store instanceof ServiceTokenStore, 'the service has no token store');
        $valkey->del($store->name);
    }
    $tokens = $container->get('conformance.tokens');
    expect($tokens instanceof ServiceAccessTokens, 'the service has no token source');

    return $tokens->accessToken();
}

/**
 * @return array{status: int, body: array<mixed>}
 */
function callAsService(ServiceCredentials $credentials, string $api, string $path): array
{
    $client = callingService($credentials)->get('api.client');
    expect($client instanceof BearerTokenHttpClient, 'the service has no API client');
    $response = $client->request('GET', sprintf('%s/v1/%s', $api, $path), ['headers' => ['Accept' => 'application/json']]);

    return ['status' => $response->getStatusCode(), 'body' => $response->toArray(false)];
}

/**
 * The container of a new process of the service, as far as its memory goes.
 */
function callingService(ServiceCredentials $credentials): ContainerInterface
{
    require_once '/srv/gm/apps/audit/vendor/autoload.php';
    foreach (['ID' => $credentials->clientId, 'SECRET' => $credentials->secret] as $name => $value) {
        $_ENV['OIDC_SERVICE_CLIENT_' . $name] = $value;
    }
    $_ENV['OIDC_SERVICE_AUDIENCE'] = $credentials->audience;
    $kernel = new class ('dev', false) extends Kernel {
        use MicroKernelTrait;

        public function registerBundles(): iterable
        {
            return [new FrameworkBundle(), new SecurityBundle(), new PlatformSecurityBundle()];
        }

        public function getProjectDir(): string
        {
            return sys_get_temp_dir() . '/service-call';
        }

        private function configureContainer(ContainerConfigurator $container): void
        {
            $container->extension('framework', ['secret' => 'conformance', 'http_client' => ['scoped_clients' => ['api.http' => ['base_uri' => env('API_URL') . '/']]]]);
            $container->extension('security', ['providers' => ['none' => ['memory' => null]], 'firewalls' => ['none' => ['security' => false]]]);
            $container->extension('platform_security', ['service_client' => true]);
            $services = $container->services();
            $services->set('logger', NullLogger::class);
            $services->set(Redis::class, Redis::class)->factory([self::class, 'valkey']);
            $services->set('api.client', BearerTokenHttpClient::class)->args([service('api.http'), service(ServiceAccessTokens::class)])->public();
            $services->alias('conformance.tokens', ServiceAccessTokens::class)->public();
            $services->alias('conformance.store', ServiceTokenStore::class)->public();
        }

        private function configureRoutes(RoutingConfigurator $routes): void {}

        public static function valkey(): Redis
        {
            $redis = new Redis();
            $redis->connect(env('VALKEY_HOST'));

            return $redis;
        }
    };
    $kernel->boot();

    return $kernel->getContainer();
}
