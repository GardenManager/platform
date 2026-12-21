<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Authorization;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tenancy\Application\AccessRepair;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Domain\Entity\OrganizationAdmin;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationAdminRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\TenantRepository;
use GardenManager\Platform\Authz\Exception\OpenFgaException;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Authz\TupleStore;
use GardenManager\Platform\Persistence\TenantTransaction;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Ulid;

/**
 * The tuples of the Tenancy module in OpenFGA. A sync reads the tuples of its object before the rows, and holds the
 * locks of the rows until its transaction ends: a tuple it finds was written after the commit of its rows, and a
 * command that removes a row waits for the sync before it deletes the tuple. A revocation flushes the changes of the
 * command first, so that its transaction holds the locks of the rows before the tuples go.
 */
final readonly class OpenFgaTenancyAccess implements TenancyAccess
{
    public function __construct(
        private TupleStore $tuples,
        private TenantTransaction $transaction,
        private TenantRepository $tenants,
        private MembershipRepository $memberships,
        private OrganizationAdminRepository $organizationAdmins,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {}

    public function grantAfterCommit(Tenant|Membership|OrganizationAdmin ...$rows): void
    {
        $grants = self::tuplesOf($rows);
        if ([] === $grants) {
            return;
        }
        $this->transaction->afterCommit(function () use ($grants): void {
            try {
                $this->tuples->write($grants);
            } catch (OpenFgaException $exception) {
                $this->logger->warning('The access that a command granted was not written to OpenFGA; the projector of identity writes it from the outbox.', [
                    'tuples' => self::describe($grants),
                    'exception' => $exception,
                ]);
            }
        });
    }

    public function revokeNow(Membership|OrganizationAdmin ...$rows): void
    {
        $tuples = self::tuplesOf($rows);
        $this->entityManager->flush();
        $this->tuples->write([], $tuples);
    }

    public function syncTenant(Ulid $tenantId): AccessRepair
    {
        $actual = $this->tuples->ofObject(TenancyTuples::tenant($tenantId));
        $expected = [];
        $tenant = $this->tenants->findForShare($tenantId);
        if (null !== $tenant) {
            $expected[] = TenancyTuples::of($tenant);
        }
        foreach ($this->memberships->ofTenantForShare($tenantId) as $membership) {
            $expected[] = TenancyTuples::of($membership);
        }

        return $this->sync($expected, $actual);
    }

    public function syncOrganization(Ulid $organizationId): AccessRepair
    {
        $actual = $this->tuples->ofObject(TenancyTuples::organization($organizationId));
        $expected = array_map(TenancyTuples::of(...), $this->organizationAdmins->ofOrganizationForShare($organizationId));

        return $this->sync($expected, $actual);
    }

    /**
     * @param list<TupleKey> $expected
     * @param list<TupleKey> $actual   every tuple of the object, of the relations identity owns or not
     */
    private function sync(array $expected, array $actual): AccessRepair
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

    /**
     * @param array<Tenant|Membership|OrganizationAdmin> $rows
     *
     * @return list<TupleKey>
     */
    private static function tuplesOf(array $rows): array
    {
        $tuples = [];
        foreach ($rows as $row) {
            $tuple = TenancyTuples::of($row);
            TenancyTuples::assertOneTenant($tuple);
            $tuples[] = $tuple;
        }

        return $tuples;
    }

    /**
     * @param list<TupleKey> $tuples
     *
     * @return list<string>
     */
    private static function describe(array $tuples): array
    {
        return array_map(static fn(TupleKey $tuple): string => $tuple->toString(), $tuples);
    }
}
