<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Authorization;

use Closure;
use GardenManager\Identity\Tenancy\Application\AccessRepair;
use GardenManager\Platform\Authz\Exception\OpenFgaException;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Authz\TupleStore;
use GardenManager\Platform\Persistence\TenantTransaction;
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
        private LoggerInterface $logger,
    ) {}

    /**
     * Writes the tuples once the transaction commits, and then runs $afterwards; a write that fails is logged.
     *
     * @param list<TupleKey>       $grants
     * @param (Closure(): void)|null $afterwards
     */
    public function writeAfterCommit(array $grants, ?Closure $afterwards = null): void
    {
        if ([] === $grants) {
            return;
        }
        foreach ($grants as $grant) {
            TenancyTuples::assertOneTenant($grant);
        }
        $this->transaction->afterCommit(function () use ($grants, $afterwards): void {
            try {
                $this->tuples->write($grants);
            } catch (OpenFgaException $exception) {
                $this->logger->warning('The access that a command granted was not written to OpenFGA; the projector of identity writes it from the outbox.', [
                    'tuples' => array_map(static fn(TupleKey $tuple): string => $tuple->toString(), $grants),
                    'exception' => $exception,
                ]);
            }
            if (null !== $afterwards) {
                $afterwards();
            }
        });
    }

    /**
     * Writes the expected tuples that an object misses and deletes those of the relations identity owns that are not
     * expected.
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
        $this->tuples->write(array_values($missing), array_values($owned));

        return new AccessRepair(count($missing), count($owned));
    }
}
