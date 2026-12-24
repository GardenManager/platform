<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Console;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tenancy\Application\AccessRepair;
use GardenManager\Identity\Tenancy\Application\GroupAccess;
use GardenManager\Identity\Tenancy\Application\RoleAccess;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;
use GardenManager\Identity\Tenancy\Infrastructure\Observability\AccessDriftMetrics;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\SystemAccessGrants;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Authz\TupleStore;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\StatusCode;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * Compares the tuples of the relations identity owns in OpenFGA with what the rows of the cell and of every tenant and organization
 * grant, read on the system connection, and syncs each object that differs, inside its tenant or outside every tenant.
 * A tuple of an object whose id is no ULID in canonical form, for a role or a group no pair of them, or for the cell no
 * UUID, which no row can grant, is deleted directly. Records the tuples it wrote and deleted as the drift, also when nothing differs.
 */
#[AsCommand(name: 'identity:authz:reconcile', description: 'Repair the authorization tuples of identity in OpenFGA that its rows do not grant or that are missing.')]
final readonly class ReconcileAccessCommand
{
    public function __construct(
        private TupleStore $tuples,
        private SystemAccessGrants $grants,
        private TenancyAccess $access,
        private RoleAccess $roles,
        private GroupAccess $groups,
        private TenantTransaction $transaction,
        private TenantContext $context,
        private EntityManagerInterface $entityManager,
        private AccessDriftMetrics $metrics,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(OutputInterface $output): int
    {
        $span = Globals::tracerProvider()->getTracer('garden-manager/identity-reconcile')->spanBuilder('identity:authz:reconcile')->startSpan();
        $scope = $span->activate();
        try {
            $succeeded = $this->reconcile($output);
            if (!$succeeded) {
                $span->setStatus(StatusCode::STATUS_ERROR);
            }

            return $succeeded ? Command::SUCCESS : Command::FAILURE;
        } catch (Throwable $exception) {
            $this->logger->error('The reconcile of the authorization tuples failed: {reason}', ['reason' => $exception->getMessage(), 'exception' => $exception]);
            self::errors($output)->writeln(sprintf('The reconcile failed: %s', $exception->getMessage()));
            $span->recordException($exception);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());

            return Command::FAILURE;
        } finally {
            $scope->detach();
            $span->end();
            Telemetry::flush();
        }
    }

    private function reconcile(OutputInterface $output): bool
    {
        $actual = [];
        foreach ($this->tuples->all() as $page) {
            foreach ($page as $tuple) {
                if (TenancyTuples::isOwned($tuple)) {
                    $actual[$tuple->object][] = $tuple;
                }
            }
        }
        $expected = $this->grants->all();

        $written = 0;
        $deleted = 0;
        $succeeded = true;
        foreach (self::differing($expected, $actual) as $object) {
            try {
                $repair = $this->repair($object, $actual[$object] ?? []);
            } catch (Throwable $failure) {
                $this->logger->error('The authorization tuples of {object} could not be repaired; the next reconcile tries again.', ['object' => $object, 'exception' => $failure]);
                self::errors($output)->writeln(sprintf('Failed to repair %s: %s', $object, $failure->getMessage()));
                $succeeded = false;

                continue;
            }
            $written += $repair->written;
            $deleted += $repair->deleted;
            if ($repair->changedAnything()) {
                $output->writeln(sprintf('Repaired %s: wrote %d and deleted %d tuple(s).', $object, $repair->written, $repair->deleted));
            }
        }
        $this->metrics->record($written, $deleted);
        if (0 === $written && 0 === $deleted) {
            $output->writeln('Every authorization tuple of identity is in step with its rows.');
        } else {
            $this->logger->warning('The reconcile wrote {written} missing and deleted {deleted} surplus authorization tuple(s).', ['written' => $written, 'deleted' => $deleted]);
        }

        return $succeeded;
    }

    /**
     * @param list<TupleKey> $actual
     */
    private function repair(string $object, array $actual): AccessRepair
    {
        [$type, $id] = explode(':', $object, 2) + ['', ''];
        if ('cell' === $type && Uuid::isValid($id, Uuid::FORMAT_RFC_4122) && strtolower($id) === $id) {
            return $this->repairCell(Uuid::fromString($id));
        }
        $ids = self::ids($type, $id);
        if (null === $ids) {
            $this->tuples->write([], $actual);

            return new AccessRepair(0, count($actual));
        }
        [$first, $second] = $ids;
        try {
            if ('organization' === $type) {
                $this->context->enterTenantLess(sprintf('The reconcile of %s', $object), 'An organization belongs to no tenant.');

                return $this->transaction->run(fn(): AccessRepair => $this->access->syncOrganization($first));
            }
            $this->context->enter($first);

            return $this->transaction->run(fn(): AccessRepair => match (true) {
                null === $second => $this->access->syncTenant($first),
                'group' === $type => $this->groups->syncGroup($first, $second),
                default => $this->roles->syncRole($first, $second),
            });
        } finally {
            $this->context->reset();
            $this->entityManager->clear();
        }
    }

    private function repairCell(Uuid $cellId): AccessRepair
    {
        try {
            $this->context->enterTenantLess(sprintf('The reconcile of %s', TenancyTuples::cell($cellId)), 'The cell belongs to no tenant.');

            return $this->transaction->run(fn(): AccessRepair => $this->access->syncCell($cellId));
        } finally {
            $this->context->reset();
            $this->entityManager->clear();
        }
    }

    /**
     * The ids in the id of an object: its own, and for a role or a group that of its tenant and then its own.
     *
     * @return array{Ulid, Ulid|null}|null null when one is no ULID in canonical form
     */
    private static function ids(string $type, string $id): ?array
    {
        $scoped = in_array($type, ['role', 'group'], true);
        $ids = [];
        foreach ($scoped ? explode('/', $id, 2) : [$id] as $part) {
            if (!Ulid::isValid($part, \Symfony\Component\Uid\Ulid::FORMAT_BASE_32) || Ulid::fromString($part)->toBase32() !== $part) {
                return null;
            }
            $ids[] = Ulid::fromString($part);
        }

        return $scoped === (2 === count($ids)) ? [$ids[0], $ids[1] ?? null] : null;
    }

    /**
     * The objects whose tuples differ from what the rows grant, in order.
     *
     * @param array<string, list<TupleKey>> $expected
     * @param array<string, list<TupleKey>> $actual
     *
     * @return list<string>
     */
    private static function differing(array $expected, array $actual): array
    {
        $keys = static fn(array $tuples): array => array_values(array_unique(array_map(static fn(TupleKey $tuple): string => $tuple->toString(), $tuples)));
        $objects = [];
        foreach (array_unique([...array_keys($expected), ...array_keys($actual)]) as $object) {
            $want = $keys($expected[$object] ?? []);
            $have = $keys($actual[$object] ?? []);
            sort($want);
            sort($have);
            if ($want !== $have) {
                $objects[] = $object;
            }
        }
        sort($objects);

        return $objects;
    }

    private static function errors(OutputInterface $output): OutputInterface
    {
        return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
    }
}
