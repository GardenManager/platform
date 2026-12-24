<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Authorization;

use Closure;
use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\AccessRepair;
use GardenManager\Platform\Authz\Exception\OpenFgaException;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Authz\TupleStore;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use Psr\Log\LoggerInterface;

/**
 * Writes the tuples that the rows of the Tenancy module grant: those of a command after its commit, and those that make
 * an object what its rows grant.
 */
final readonly class AccessTupleWriter
{
    public function __construct(
        private TupleStore $tuples,
        private TenantTransaction $transaction,
        private TenantContext $context,
        private Connection $connection,
        private LoggerInterface $logger,
    ) {}

    /**
     * Writes the tuples once the transaction commits, and then runs $afterwards; a write that fails is logged. Inside a
     * tenant it writes only what $standing still grants, in a second transaction that holds the locks of its rows until
     * the tuples are written: a command that revokes them meanwhile waits and deletes the tuples, and what one revoked
     * before is not written. The second transaction waits for a lock as long as the lock_timeout of the first one allows.
     * Once it wrote a grant, it deletes $replaced. Outside every tenant a command only grants the access of rows that it
     * creates itself, or of the operator of the cell, which nothing revokes; neither replaces anything.
     *
     * @param list<TupleKey>            $grants
     * @param Closure(): list<TupleKey> $standing what the rows of the grants grant now, the rows locked for share
     * @param (Closure(): void)|null    $afterwards
     * @param list<TupleKey>            $replaced
     */
    public function writeAfterCommit(array $grants, Closure $standing, ?Closure $afterwards = null, array $replaced = []): void
    {
        if ([] === $grants) {
            return;
        }
        foreach ($grants as $grant) {
            TenancyTuples::assertOneTenant($grant);
        }
        $inTenant = null !== $this->context->current();
        $lockTimeout = $inTenant ? $this->connection->createQueryBuilder()->select("current_setting('lock_timeout')")->fetchOne() : null;
        $this->transaction->afterCommit(function () use ($grants, $standing, $afterwards, $replaced, $inTenant, $lockTimeout): void {
            try {
                $inTenant ? $this->transaction->run(function () use ($grants, $standing, $replaced, $lockTimeout): void {
                    $this->connection->createQueryBuilder()->select("set_config('lock_timeout', :timeout, true)")->setParameter('timeout', $lockTimeout)->executeQuery()->free();
                    $granted = self::common($grants, $standing());
                    $this->tuples->write($granted);
                    $this->tuples->write([], [] === $granted ? [] : $replaced);
                }) : $this->tuples->write($grants);
            } catch (OpenFgaException $exception) {
                $this->logger->warning('The access that a command granted was not fully written to OpenFGA; the projector of identity writes it from the outbox.', [
                    'tuples' => array_map(static fn(TupleKey $tuple): string => $tuple->toString(), $grants),
                    'exception' => $exception,
                ]);
            } finally {
                if (null !== $afterwards) {
                    $afterwards();
                }
            }
        });
    }

    /**
     * Writes the expected tuples that an object misses and deletes those of the relations identity owns that are not
     * expected, one that another tuple of the same user replaces only after that was written, so that a member whose role
     * changed keeps the tenant.
     *
     * @param list<TupleKey> $expected
     * @param list<TupleKey> $actual   every tuple of the object, of the relations identity owns or not
     */
    public function repair(array $expected, array $actual): AccessRepair
    {
        $owned = [];
        foreach ($actual as $tuple) {
            if (TenancyTuples::isOwned($tuple)) {
                $owned[$tuple->toString()] = $tuple;
            }
        }
        $missing = [];
        foreach ($expected as $tuple) {
            if (!array_key_exists($tuple->toString(), $owned)) {
                TenancyTuples::assertOneTenant($tuple);
                $missing[$tuple->toString()] = $tuple;
            }
            unset($owned[$tuple->toString()]);
        }
        $replaced = array_filter($owned, static fn(TupleKey $tuple): bool => str_starts_with($tuple->user, 'user:') && array_any($missing, static fn(TupleKey $new): bool => $new->user === $tuple->user && $new->object === $tuple->object));
        $this->tuples->write(array_values($missing), array_values(array_diff_key($owned, $replaced)));
        $this->tuples->write([], array_values($replaced));

        return new AccessRepair(count($missing), count($owned));
    }

    /**
     * @param list<TupleKey> $grants
     * @param list<TupleKey> $standing
     *
     * @return list<TupleKey> the grants that still stand
     */
    private static function common(array $grants, array $standing): array
    {
        $granted = array_map(static fn(TupleKey $tuple): string => $tuple->toString(), $standing);

        return array_values(array_filter($grants, static fn(TupleKey $tuple): bool => in_array($tuple->toString(), $granted, true)));
    }
}
