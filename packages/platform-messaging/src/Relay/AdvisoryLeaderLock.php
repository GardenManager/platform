<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Relay;

use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\ParameterType;
use GardenManager\Platform\Persistence\System\SystemConnection;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A session-level advisory lock on the system connection, which must reach PostgreSQL directly: a pooler in
 * transaction mode would hand the session to another client. The leader works on the same connection, so a failure of
 * a statement tells it that the lock may be gone; TCP keepalives bound how long the server keeps the lock of a leader
 * whose host vanished.
 */
final class AdvisoryLeaderLock implements LeaderLock, ResetInterface
{
    /**
     * The lock of the outbox relay. Advisory locks are per database, and each service has its own.
     */
    public const int KEY = 1_965_118_257;

    private const array KEEPALIVES = ['tcp_keepalives_idle' => '10', 'tcp_keepalives_interval' => '5', 'tcp_keepalives_count' => '3'];

    private bool $held = false;

    public function __construct(
        private readonly SystemConnection $connection,
        private readonly int $key = self::KEY,
    ) {}

    public function acquire(): bool
    {
        if ($this->held) {
            return true;
        }
        $query = $this->connection->createQueryBuilder();
        foreach (self::KEEPALIVES as $setting => $value) {
            $query->addSelect(sprintf('set_config(%s, %s, false)', $query->createNamedParameter($setting), $query->createNamedParameter($value)));
        }
        $query->addSelect(sprintf('pg_try_advisory_lock(%s) AS acquired', $query->createNamedParameter($this->key, ParameterType::INTEGER)));
        $row = $query->executeQuery()->fetchAssociative();
        $this->held = is_array($row) && true === ($row['acquired'] ?? null);

        return $this->held;
    }

    public function held(): bool
    {
        if (!$this->held) {
            return false;
        }
        try {
            $held = $this->connection->createQueryBuilder()
                ->select('count(*)')
                ->from('pg_locks')
                ->where("locktype = 'advisory'")
                ->andWhere('pid = pg_backend_pid()')
                ->andWhere('granted')
                ->andWhere('classid = 0')
                ->andWhere('objid = :key')
                ->andWhere('objsubid = 1')
                ->setParameter('key', $this->key, ParameterType::INTEGER)
                ->executeQuery()
                ->fetchOne();
        } catch (DbalException $exception) {
            $this->lose();

            throw $exception;
        }
        if (1 !== $held) {
            $this->lose();
        }

        return $this->held;
    }

    public function release(): void
    {
        if (!$this->held) {
            return;
        }
        $this->held = false;
        try {
            $this->connection->createQueryBuilder()
                ->select('pg_advisory_unlock(:key)')
                ->setParameter('key', $this->key, ParameterType::INTEGER)
                ->executeQuery();
        } catch (DbalException) {
            $this->connection->close();
        }
    }

    public function lose(): void
    {
        $this->held = false;
        $this->connection->close();
    }

    public function reset(): void
    {
        $this->release();
    }
}
