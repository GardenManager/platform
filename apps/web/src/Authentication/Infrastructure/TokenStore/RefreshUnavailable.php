<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\TokenStore;

use RuntimeException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The access token of the session expired and cannot be refreshed right now; the tokens stay in the store and a later
 * request tries again. As a transport exception it makes the call of an API that needs the token an
 * ApiTransportFailed, which web presents as an API it cannot reach.
 */
final class RefreshUnavailable extends RuntimeException implements TransportExceptionInterface
{
    /**
     * @param string $reason without a token
     */
    public static function provider(string $reason): self
    {
        return new self(sprintf('The provider did not answer the refresh of the tokens: %s', $reason));
    }

    public static function expired(): self
    {
        return new self('The access token of the session expired and could not be refreshed.');
    }
}
