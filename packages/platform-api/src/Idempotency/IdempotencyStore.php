<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Idempotency;

use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use LogicException;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Ulid;

/**
 * The idempotency keys in the table idempotency_key of the service's database, read and written in the transaction of
 * the request. A claim becomes visible to other requests only when that transaction commits, together with the answer
 * it recorded; a request that fails leaves nothing. The table has the columns id, its primary key, principal,
 * idempotency_key, fingerprint, response_status, response_headers, response_body, resource_id and created_at, and a
 * unique constraint on principal and idempotency_key, which may start with the tenant of the row.
 */
final readonly class IdempotencyStore
{
    public const string TABLE = 'idempotency_key';

    /**
     * The headers of an answer that its replay repeats.
     */
    private const array RECORDED_HEADERS = ['Content-Type', 'Content-Location', 'Location', 'ETag'];

    private const string LOCK_NOT_AVAILABLE = '55P03';

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private int $retentionSeconds,
        private int $lockTimeoutMilliseconds,
    ) {}

    /**
     * Claims the key of the principal for a request with the fingerprint and returns null, or returns the request that
     * recorded it within the retention. A concurrent request that claimed the key first holds it until its transaction
     * ends: this call waits, then returns that request, or claims the key when the other one rolled back.
     *
     * @throws IdempotencyKeyInProgress when the other transaction does not end within the lock timeout
     */
    public function claim(string $principal, string $key, string $fingerprint): ?RecordedRequest
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('An idempotency key is claimed in the transaction of the request, and none is open.');
        }
        $recorded = $this->find($principal, $key);
        if (null !== $recorded && $recorded->createdAt > $this->clock->now()->sub(new DateInterval(sprintf('PT%dS', $this->retentionSeconds)))) {
            return $recorded;
        }
        if ($this->insert($principal, $key, $fingerprint, null !== $recorded)) {
            return null;
        }

        return $this->find($principal, $key) ?? throw new LogicException(sprintf('The idempotency key "%s" vanished after a concurrent claim.', $key));
    }

    /**
     * Records the answer of the request that claimed the key, unless its transaction rolled back. An answer without
     * a UTF-8 body cannot be replayed, so its claim is removed.
     */
    public function record(string $principal, string $key, Response $response): void
    {
        if (!$this->connection->isTransactionActive()) {
            return;
        }
        $body = $response->getContent();
        if (false === $body || !mb_check_encoding($body, 'UTF-8')) {
            $this->delete($principal, $key);

            return;
        }
        $headers = [];
        foreach (self::RECORDED_HEADERS as $name) {
            $value = $response->headers->get($name);
            if (null !== $value) {
                $headers[$name] = $value;
            }
        }

        $query = $this->connection->createQueryBuilder()
            ->update(self::TABLE)
            ->set('response_status', ':status')
            ->set('response_headers', ':headers')
            ->set('response_body', ':body')
            ->set('resource_id', ':resource')
            ->setParameter('status', $response->getStatusCode(), Types::INTEGER)
            ->setParameter('headers', $headers, Types::JSON)
            ->setParameter('body', $body, Types::TEXT)
            ->setParameter('resource', self::resourceId($body));
        $this->whereKey($query, $principal, $key)->executeStatement();
    }

    private function find(string $principal, string $key): ?RecordedRequest
    {
        $query = $this->connection->createQueryBuilder()
            ->select('fingerprint', 'response_status', 'response_headers', 'response_body', 'created_at')
            ->from(self::TABLE);
        $row = $this->whereKey($query, $principal, $key)->fetchAssociative();
        if (false === $row) {
            return null;
        }
        $status = $row['response_status'] ?? null;
        $body = $row['response_body'] ?? null;
        $headers = is_string($row['response_headers'] ?? null) ? json_decode($row['response_headers'], true) : null;
        $createdAt = $this->connection->convertToPHPValue($row['created_at'] ?? null, Types::DATETIMETZ_IMMUTABLE);
        $fingerprint = $row['fingerprint'] ?? null;
        if (!is_int($status) || !is_string($body) || !is_array($headers) || !$createdAt instanceof DateTimeImmutable || !is_string($fingerprint)) {
            throw new LogicException(sprintf('The idempotency key "%s" has no recorded answer.', $key));
        }

        $recordedHeaders = [];
        foreach ($headers as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $recordedHeaders[$name] = $value;
            }
        }

        return new RecordedRequest($fingerprint, $status, $recordedHeaders, $body, $createdAt);
    }

    /**
     * False when a concurrent request claimed the key first and committed.
     *
     * @throws IdempotencyKeyInProgress
     */
    private function insert(string $principal, string $key, string $fingerprint, bool $replacesExpired): bool
    {
        $query = $this->connection->createQueryBuilder()
            ->insert(self::TABLE)
            ->values([
                'id' => ':id',
                'principal' => ':principal',
                'idempotency_key' => ':key',
                'fingerprint' => ':fingerprint',
                'created_at' => ':now',
            ])
            ->setParameter('id', new Ulid()->toRfc4122())
            ->setParameter('principal', $principal)
            ->setParameter('key', $key)
            ->setParameter('fingerprint', $fingerprint)
            ->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE);

        try {
            // A savepoint keeps the transaction of the request usable after the unique violation.
            $this->connection->transactional(function () use ($query, $principal, $key, $replacesExpired): void {
                $before = $this->connection->createQueryBuilder()->select("current_setting('lock_timeout')")->fetchOne();
                $this->setLockTimeout((string) $this->lockTimeoutMilliseconds);
                if ($replacesExpired) {
                    $this->delete($principal, $key);
                }
                $query->executeStatement();
                $this->setLockTimeout(is_string($before) ? $before : '0');
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        } catch (DriverException $exception) {
            throw self::LOCK_NOT_AVAILABLE === $exception->getSQLState() ? IdempotencyKeyInProgress::key($key, $exception) : $exception;
        }

        return true;
    }

    /**
     * Until the savepoint around it is rolled back or the transaction ends.
     */
    private function setLockTimeout(string $timeout): void
    {
        $this->connection->createQueryBuilder()
            ->select("set_config('lock_timeout', :timeout, true)")
            ->setParameter('timeout', $timeout)
            ->fetchOne();
    }

    /**
     * The ULID in the id of a JSON object, the resource that the answer is about.
     */
    private static function resourceId(string $body): ?string
    {
        $answer = json_decode($body, true);
        $id = is_array($answer) ? $answer['id'] ?? null : null;

        return is_string($id) && Ulid::isValid($id, \Symfony\Component\Uid\Ulid::FORMAT_BASE_32) ? Ulid::fromString($id)->toRfc4122() : null;
    }

    private function delete(string $principal, string $key): void
    {
        $this->whereKey($this->connection->createQueryBuilder()->delete(self::TABLE), $principal, $key)->executeStatement();
    }

    private function whereKey(QueryBuilder $query, string $principal, string $key): QueryBuilder
    {
        return $query
            ->where($query->expr()->eq('principal', ':principal'))
            ->andWhere($query->expr()->eq('idempotency_key', ':key'))
            ->setParameter('principal', $principal)
            ->setParameter('key', $key);
    }
}
