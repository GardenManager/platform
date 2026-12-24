<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\TokenStore;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

/**
 * The tokens of a session, refreshed ahead of the expiry of the access token by one request at a time.
 *
 * The request that finds a stale access token takes the lock of the session, reads the store again and asks the
 * provider only when the token is still stale. Any other request waits for the lock and finds the new tokens. Only the
 * token store writes the result, and only while the session still has tokens, so a session that ended meanwhile stays
 * without. A request whose refresh was unavailable does not try again for its other calls.
 */
final readonly class SessionTokens
{
    /** The attribute of the main request that refreshed the tokens. */
    public const string REFRESHED = '_authentication.tokens_refreshed';

    /** The attribute of the main request that could not refresh the tokens. */
    private const string UNAVAILABLE = '_authentication.token_refresh_unavailable';

    public const string LOCK_PREFIX = 'web:token-refresh:';
    /** Seconds before its expiry from which an access token is refreshed; a call may take 5 s. */
    public const int LEEWAY = 30;
    /** Seconds an access token must still be valid to be used without a refresh, as long as a call may take. */
    public const int LAST_USE = 5;
    /** Seconds the lock lives, more than the discovery, token and JWKS requests of a refresh take, 5 s each at most. */
    public const float LOCK_LIFETIME = 30.0;

    private const int POLL_MICROSECONDS = 50_000;

    /**
     * @param int   $maxAge      seconds after the login in which its tokens are refreshed
     * @param float $lockTimeout seconds a request waits for the lock
     */
    public function __construct(
        private TokenStore $store,
        private RefreshGrant $grant,
        private LockFactory $locks,
        private RequestStack $requests,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private int $maxAge,
        private float $lockTimeout,
    ) {}

    /**
     * The tokens of the session with an access token to use now, or null when it has none.
     *
     * @throws LoginExpired       when only a new login brings an access token
     * @throws RefreshUnavailable when the access token expired and cannot be refreshed right now
     */
    public function of(string $sessionId): ?OidcTokens
    {
        $tokens = $this->store->load($sessionId);
        if (null === $tokens || !$this->expiresWithin($tokens, self::LEEWAY)) {
            return $tokens;
        }
        $request = $this->requests->getMainRequest();
        if (true === $request?->attributes->get(self::UNAVAILABLE)) {
            return $this->whileValid($tokens);
        }

        // The id of a session is a credential, so the name of the lock, which its exceptions show, is a hash of it.
        $lock = $this->locks->createLock(self::LOCK_PREFIX . hash('sha256', $sessionId), self::LOCK_LIFETIME);
        if (!$this->acquire($lock)) {
            $this->logger->warning('Another request did not finish the refresh of the tokens within {seconds} s.', ['seconds' => $this->lockTimeout]);
            $request?->attributes->set(self::UNAVAILABLE, true);

            return $this->whileValid($this->store->load($sessionId) ?? throw LoginExpired::sessionEnded());
        }

        try {
            $tokens = $this->store->load($sessionId) ?? throw LoginExpired::sessionEnded();

            return $this->expiresWithin($tokens, self::LEEWAY) ? $this->refresh($sessionId, $tokens) : $tokens;
        } finally {
            $lock->release();
        }
    }

    private function refresh(string $sessionId, OidcTokens $tokens): OidcTokens
    {
        $tooOld = $this->clock->now()->getTimestamp() >= $tokens->loggedInAt + $this->maxAge;
        if ($tooOld || null === $tokens->refreshToken) {
            if (!$this->expiresWithin($tokens, self::LAST_USE)) {
                return $tokens;
            }
            $this->store->delete($sessionId);

            throw $tooOld ? LoginExpired::tooOld() : LoginExpired::withoutRefreshToken();
        }

        try {
            $refreshed = $this->grant->refresh($tokens);
        } catch (RefreshUnavailable $exception) {
            $this->logger->warning('{message}', ['message' => $exception->getMessage()]);
            $this->requests->getMainRequest()?->attributes->set(self::UNAVAILABLE, true);

            return $this->whileValid($tokens);
        } catch (LoginExpired $exception) {
            $this->store->delete($sessionId);

            throw $exception;
        }
        if (!$this->store->replace($sessionId, $refreshed)) {
            throw LoginExpired::sessionEnded();
        }
        $this->requests->getMainRequest()?->attributes->set(self::REFRESHED, true);

        return $refreshed;
    }

    /**
     * @throws RefreshUnavailable
     */
    private function whileValid(OidcTokens $tokens): OidcTokens
    {
        return $this->expiresWithin($tokens, self::LAST_USE) ? throw RefreshUnavailable::expired() : $tokens;
    }

    /**
     * False when the provider reported no expiry: then only the refusal of an API tells it.
     */
    private function expiresWithin(OidcTokens $tokens, int $seconds): bool
    {
        return null !== $tokens->accessTokenExpiresAt && $this->clock->now()->getTimestamp() + $seconds >= $tokens->accessTokenExpiresAt;
    }

    private function acquire(SharedLockInterface $lock): bool
    {
        $deadline = hrtime(true) + (int) ($this->lockTimeout * 1e9);
        while (!$lock->acquire()) {
            if (hrtime(true) >= $deadline) {
                return false;
            }
            usleep(self::POLL_MICROSECONDS);
        }

        return true;
    }
}
