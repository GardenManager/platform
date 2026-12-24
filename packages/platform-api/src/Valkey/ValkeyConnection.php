<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Valkey;

use LogicException;
use Override;
use Redis;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Exception\InvalidArgumentException;
use Symfony\Component\Cache\Traits\RedisProxy;

/**
 * The lazy connection of an application to Valkey, its Redis service, with bounded waits.
 *
 * It connects at its first command. Once a connect or a command failed, every further command fails at once until
 * kernel.reset, before the next request or message, but for PAUSE seconds at most. kernel.reset drops a failed
 * connection, so the next request opens another one, and keeps a working one.
 *
 * A connect that fails and a command during the pause throw the InvalidArgumentException of Symfony Cache, a command that
 * fails on an open connection a RedisException. RedisProxy passes every command on to initializeLazyObject().
 */
// @phpstan-ignore class.extendsInternalClass (Symfony Cache has no public lazy Redis.)
final class ValkeyConnection extends RedisProxy
{
    /** Seconds a connect may take. */
    public const float CONNECT_TIMEOUT = 0.5;
    /** Seconds the answer to a command may take. */
    public const float READ_TIMEOUT = 1.0;
    /** Seconds without another connect after a failure, unless kernel.reset ends them. */
    public const float PAUSE = 5.0;

    /** Attempts to open a connection again that Valkey closed, each of which may take CONNECT_TIMEOUT. */
    private const int RECONNECTS = 1;

    private ?Redis $open = null;
    /** In nanoseconds of hrtime(). */
    private ?float $pausedUntil = null;

    // The constructor of the parent connects.
    // @phpstan-ignore constructor.missingParentCall
    private function __construct(
        private readonly string $url,
        private readonly float $pause,
    ) {}

    /**
     * @param string $url   a DSN of Symfony Cache for one server, whose query may set another timeout and read_timeout
     * @param float  $pause seconds
     */
    public static function fromUrl(string $url, float $pause = self::PAUSE): Redis
    {
        return new self($url, $pause);
    }

    #[Override]
    public function initializeLazyObject(): Redis
    {
        if ($this->hasFailed()) {
            $this->fail();
        }
        if (null !== $this->pausedUntil && hrtime(true) < $this->pausedUntil) {
            throw new InvalidArgumentException('Valkey failed a moment ago and is not asked again yet.');
        }
        try {
            $this->open ??= $this->connection();
        } catch (InvalidArgumentException $exception) {
            $this->fail();

            throw $exception;
        }
        $this->pausedUntil = null;

        return $this->open;
    }

    /**
     * True also during the pause, because kernel.reset skips a lazy object that is not initialized.
     */
    #[Override]
    public function isLazyObjectInitialized(bool $partial = false): bool
    {
        return null !== $this->open || null !== $this->pausedUntil;
    }

    #[Override]
    public function resetLazyObject(): bool
    {
        $this->open = null;
        $this->pausedUntil = null;

        return true;
    }

    #[Override]
    public function reset(): bool
    {
        $this->pausedUntil = null;

        return !$this->hasFailed() || $this->resetLazyObject();
    }

    private function connection(): Redis
    {
        $redis = RedisAdapter::createConnection($this->url, ['timeout' => self::CONNECT_TIMEOUT, 'read_timeout' => self::READ_TIMEOUT]);
        if (!$redis instanceof Redis) {
            throw new LogicException('REDIS_URL does not name a single Valkey server.');
        }
        // The option belongs to the open connection; before connect() it is lost.
        $redis->setOption(Redis::OPT_MAX_RETRIES, self::RECONNECTS);

        return $redis;
    }

    /**
     * Whether a command failed on the connection. One that Valkey closed since its last command counts as open: phpredis
     * opens it again at the next command.
     */
    private function hasFailed(): bool
    {
        return null !== $this->open && !$this->open->isConnected();
    }

    private function fail(): void
    {
        $this->open = null;
        $this->pausedUntil = hrtime(true) + $this->pause * 1e9;
    }
}
