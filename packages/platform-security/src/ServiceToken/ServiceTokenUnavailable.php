<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\ServiceToken;

use RuntimeException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The service has no access token and gets none right now. As a transport exception it makes the call of an API that
 * needs the token an ApiTransportFailed. It has no previous exception, since the message of an HTTP exception may quote
 * the provider.
 */
final class ServiceTokenUnavailable extends RuntimeException implements TransportExceptionInterface
{
    /**
     * @param string $reason without a token or a secret
     */
    public static function provider(string $clientId, string $reason): self
    {
        return new self(sprintf('The provider issued no access token to the client "%s": %s', $clientId, $reason));
    }

    public static function busy(string $clientId, float $seconds): self
    {
        return new self(sprintf('Another process did not get the access token of the client "%s" within %s s.', $clientId, $seconds));
    }
}
