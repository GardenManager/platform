<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\ServiceToken;

use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\ApiClient\AccessTokenSource;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use RedisException;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

/**
 * The access token of the service itself, for the scoped client of an API that it calls without a user.
 *
 * It comes from the memory of the worker, else from Valkey, else from the provider, which one process at a time asks
 * under a lock, after it read Valkey again. Any other process waits for the lock and finds the new token. While Valkey
 * cannot be reached each process asks the provider for itself; a lazy connection of Symfony Cache reports a server it
 * cannot connect to with an InvalidArgumentException.
 */
#[WorkerState(reason: 'The token names the service and no request or tenant; its times decide how long it is used.')]
final class ServiceAccessTokens implements AccessTokenSource
{
    /** Seconds the lock lives, more than the discovery and the token request take. */
    private const float LOCK_LIFETIME = 15.0;
    /** Seconds a process waits for the lock. */
    private const float LOCK_TIMEOUT = 6.0;
    private const int POLL_MICROSECONDS = 20_000;

    /** Seconds after a failure in which this process does not ask again. */
    private const int PAUSE = 5;

    private ?ServiceToken $token = null;
    private ?string $failure = null;
    private int $pausedUntil = 0;

    public function __construct(
        private readonly ServiceClient $client,
        private readonly ClientCredentialsGrant $grant,
        private readonly ServiceTokenStore $store,
        private readonly LockFactory $locks,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly float $lockTimeout = self::LOCK_TIMEOUT,
    ) {}

    /**
     * @throws ServiceTokenUnavailable
     */
    public function accessToken(): string
    {
        if (null === $this->token || !$this->isFresh($this->token)) {
            $this->token = $this->shared() ?? $this->token;
        }
        if (null === $this->token || !$this->isFresh($this->token)) {
            $this->token = $this->renewed($this->token);
        }

        return $this->token->value;
    }

    /**
     * @param ServiceToken|null $current the token to use on when no new one comes
     *
     * @throws ServiceTokenUnavailable
     */
    private function renewed(?ServiceToken $current): ServiceToken
    {
        $now = $this->clock->now()->getTimestamp();
        if (null !== $this->failure && $now < $this->pausedUntil) {
            return null !== $current && $current->isUsable($now) ? $current : throw new ServiceTokenUnavailable($this->failure);
        }
        try {
            $token = $this->requested();
            $this->failure = null;

            return $token;
        } catch (ServiceTokenUnavailable $exception) {
            $now = $this->clock->now()->getTimestamp();
            $this->failure = $exception->getMessage();
            $this->pausedUntil = $now + self::PAUSE;
            if (null === $current || !$current->isUsable($now)) {
                throw $exception;
            }
            $this->logger->warning('{message} The earlier token is used while it is valid.', ['message' => $exception->getMessage()]);

            return $current;
        }
    }

    /**
     * @throws ServiceTokenUnavailable
     */
    private function requested(): ServiceToken
    {
        $lock = $this->lock();
        try {
            $shared = $this->shared();
            if (null !== $shared && $this->isFresh($shared)) {
                return $shared;
            }
            $token = $this->grant->request();
            $this->share($token);

            return $token;
        } finally {
            try {
                $lock?->release();
            } catch (LockException) {
                $this->logger->warning('The lock on the access token of the service was not released; it expires within {seconds} s.', ['seconds' => self::LOCK_LIFETIME]);
            }
        }
    }

    /**
     * @return SharedLockInterface|null null when Valkey cannot lock
     *
     * @throws ServiceTokenUnavailable when another process holds the lock for too long
     */
    private function lock(): ?SharedLockInterface
    {
        $lock = $this->locks->createLock($this->store->name . ':lock', self::LOCK_LIFETIME);
        $deadline = hrtime(true) + (int) ($this->lockTimeout * 1e9);
        try {
            while (!$lock->acquire()) {
                if (hrtime(true) >= $deadline) {
                    throw ServiceTokenUnavailable::busy($this->client->id, $this->lockTimeout);
                }
                usleep(self::POLL_MICROSECONDS);
            }
        } catch (LockException|RedisException|InvalidArgumentException) {
            $this->logger->warning('Valkey does not lock the access token of the service, so this process asks the provider for one of its own.');

            return null;
        }

        return $lock;
    }

    private function shared(): ?ServiceToken
    {
        try {
            return $this->store->load();
        } catch (RedisException|InvalidArgumentException) {
            $this->logger->warning('Valkey does not answer the access token of the service.');

            return null;
        }
    }

    private function share(ServiceToken $token): void
    {
        try {
            $this->store->save($token);
        } catch (RedisException|InvalidArgumentException) {
            $this->logger->warning('Valkey does not store the access token of the service.');
        }
    }

    private function isFresh(ServiceToken $token): bool
    {
        return $token->isFresh($this->clock->now()->getTimestamp());
    }
}
