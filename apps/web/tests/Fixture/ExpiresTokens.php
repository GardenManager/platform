<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use GardenManager\Web\Authentication\Infrastructure\TokenStore\OidcTokens;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;

/**
 * Changes when the access token of a session in the token store expires, for a KernelTestCase.
 */
trait ExpiresTokens
{
    use Services;

    /**
     * @param int $in seconds from now, negative for a token that expired
     */
    private static function expireAccessToken(string $sessionId, int $in = -1): OidcTokens
    {
        $store = self::service(TokenStore::class);
        $tokens = $store->load($sessionId);
        self::assertInstanceOf(OidcTokens::class, $tokens);
        $expired = new OidcTokens($tokens->accessToken, $tokens->idToken, $tokens->refreshToken, time() + $in, $tokens->loggedInAt);
        $store->save($sessionId, $expired);

        return $expired;
    }
}
