<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Idempotency;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use LogicException;
use stdClass;
use Symfony\Component\Uid\Ulid;

/**
 * The recorded answers about a resource, those whose JSON object has its id. The key of an answer stays used, so that a
 * repeated request still runs nothing.
 */
final readonly class RecordedAnswers
{
    public function __construct(
        private Connection $connection,
    ) {}

    /**
     * Replaces a field with null in every recorded answer about the resource that the current transaction sees, of any
     * principal. Whoever records such an answer holds the lock of the resource, which the caller holds now.
     */
    public function erase(Ulid $resourceId, string $field): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('A recorded answer is changed in the transaction that changes its resource, and none is open.');
        }
        $query = $this->connection->createQueryBuilder();
        $answers = $query
            ->select('id', 'response_body')
            ->from(IdempotencyStore::TABLE)
            ->where($query->expr()->eq('resource_id', ':resource'))
            ->setParameter('resource', $resourceId->toRfc4122())
            ->fetchAllKeyValue();
        foreach ($answers as $id => $body) {
            $answer = is_string($body) ? json_decode($body, flags: JSON_THROW_ON_ERROR) : null;
            if (!$answer instanceof stdClass || !isset($answer->{$field})) {
                continue;
            }
            $answer->{$field} = null;
            $update = $this->connection->createQueryBuilder();
            $update
                ->update(IdempotencyStore::TABLE)
                ->set('response_body', ':body')
                ->where($update->expr()->eq('id', ':id'))
                ->setParameter('body', json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), Types::TEXT)
                ->setParameter('id', $id)
                ->executeStatement();
        }
    }

    /**
     * Deletes the keys and answers of every request inside a tenant, for a tenant that goes, so that no key protects from
     * a repetition any more. It runs inside the tenant, which $tenantId names too.
     */
    public function deleteOfTenant(Ulid $tenantId): void
    {
        $this->deleteWhere('tenant_id', $tenantId);
    }

    /**
     * Deletes the keys and answers about a resource that goes, which the current transaction sees.
     */
    public function deleteAbout(Ulid $resourceId): void
    {
        $this->deleteWhere('resource_id', $resourceId);
    }

    private function deleteWhere(string $column, Ulid $id): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('A recorded answer is deleted in the transaction that deletes its resource, and none is open.');
        }
        $query = $this->connection->createQueryBuilder();
        $query->delete(IdempotencyStore::TABLE)->where($query->expr()->eq($column, ':id'))->setParameter('id', $id->toRfc4122())->executeStatement();
    }
}
