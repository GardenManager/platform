<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Tests\Fixture;

use GardenManager\Platform\Security\ServiceToken\ClientCredentialsGrant;
use GardenManager\Platform\Security\ServiceToken\ServiceAccessTokens;
use GardenManager\Platform\Security\ServiceToken\ServiceClient;
use GardenManager\Platform\Security\ServiceToken\ServiceTokenStore;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Redis;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\RedisStore;

/**
 * The parts of the token source of one process, as PlatformSecurityBundle wires them.
 */
final class ServiceTokens
{
    public const string SECRET = 'the-client-secret';

    /**
     * @param callable $provider the response factory of the HTTP client
     */
    public static function source(Redis $redis, callable $provider, ClockInterface $clock, LoggerInterface $logger, string $clientId, float $lockTimeout = 6.0, string $secret = self::SECRET): ServiceAccessTokens
    {
        $client = ServiceClient::fromEnvironment($clientId, $secret, '');

        return new ServiceAccessTokens(
            $client,
            new ClientCredentialsGrant($client, TokenEndpoint::settings(), new MockHttpClient($provider), new ArrayAdapter(), $clock),
            self::store($redis, $clock, $clientId, $secret),
            new LockFactory(new RedisStore($redis)),
            $clock,
            $logger,
            $lockTimeout,
        );
    }

    public static function store(Redis $redis, ClockInterface $clock, string $clientId, string $secret = self::SECRET): ServiceTokenStore
    {
        return new ServiceTokenStore($redis, ServiceClient::fromEnvironment($clientId, $secret, ''), TokenEndpoint::settings(), $clock);
    }
}
