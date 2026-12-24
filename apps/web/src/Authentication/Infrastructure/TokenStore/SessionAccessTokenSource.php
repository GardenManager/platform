<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\TokenStore;

use GardenManager\Platform\ApiClient\AccessTokenSource;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The access token of the session of the main request, refreshed when it is about to expire; none without a session or
 * tokens. The ID token never leaves the store this way.
 */
final readonly class SessionAccessTokenSource implements AccessTokenSource
{
    public function __construct(
        private RequestStack $requests,
        private SessionTokens $tokens,
    ) {}

    public function accessToken(): ?string
    {
        $request = $this->requests->getMainRequest();
        $sessionId = null !== $request && $request->hasSession() ? $request->getSession()->getId() : '';

        return '' === $sessionId ? null : $this->tokens->of($sessionId)?->accessToken;
    }
}
