<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\TokenStore;

use RuntimeException;

/**
 * The session has no access token and gets none without a new login. The tokens are deleted from the store.
 * RestartLoginOnRefusedToken turns it into a new login.
 */
final class LoginExpired extends RuntimeException
{
    /**
     * @param string $reason without a token
     */
    public static function refused(string $reason): self
    {
        return new self(sprintf('The provider refused to refresh the tokens of the session: %s', $reason));
    }

    public static function withoutRefreshToken(): self
    {
        return new self('The access token of the session expired and the provider issued no refresh token.');
    }

    public static function tooOld(): self
    {
        return new self('The login of the session is too old for another refresh of its tokens.');
    }

    public static function sessionEnded(): self
    {
        return new self('The session ended while its tokens were to be refreshed.');
    }
}
