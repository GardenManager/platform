<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Integration\AuditLog\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use GardenManager\Audit\AuditLog\Domain\Persistence\AuditEntryRepository;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryFilter;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryPosition;
use GardenManager\Audit\AuditLog\Infrastructure\Persistence\DoctrineAuditEntryRepository;
use GardenManager\Audit\Tests\Fixture\AuditLog\StoredAuditEntries;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The plans PostgreSQL makes for the queries of the audit log, as the app role inside the tenant: the partitions of the
 * months that a time range or the position of a cursor rules out are left out. The query is the one the repository ran,
 * as the Doctrine profiler of the test environment recorded it.
 */
#[CoversClass(DoctrineAuditEntryRepository::class)]
final class AuditEntryPartitionPruningTest extends KernelTestCase
{
    private Ulid $tenant;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->tenant = new Ulid();
        StoredAuditEntries::addAll($this->tenant, [
            [StoredAuditEntries::month()->modify('+1 hour'), []],
            [StoredAuditEntries::month(1)->modify('+1 hour'), []],
        ]);
        $this->service(TenantContext::class)->enter($this->tenant);
    }

    public function testAOneMonthRangeScansOnlyThePartitionOfThatMonth(): void
    {
        $month = StoredAuditEntries::month(1);
        $filter = new AuditEntryFilter(from: $month, to: StoredAuditEntries::month(2));

        $partitions = $this->partitionsScannedBy(fn(AuditEntryRepository $entries): array => $entries->newestOlderThan($this->tenant, $filter, null, 51));

        self::assertSame([self::partitionOf(1)], $partitions);
    }

    public function testARangeAndTheOtherFiltersTogetherScanOnlyThePartitionOfTheRange(): void
    {
        $filter = new AuditEntryFilter(StoredAuditEntries::ACTOR, resourceType: 'identity.tenant', resourceId: Uuid::fromString($this->tenant->toRfc4122()), from: StoredAuditEntries::month(), to: StoredAuditEntries::month(1));

        $partitions = $this->partitionsScannedBy(fn(AuditEntryRepository $entries): array => $entries->newestOlderThan($this->tenant, $filter, null, 51));

        self::assertSame([self::partitionOf(0)], $partitions);
    }

    public function testWithoutARangeEveryPartitionIsScanned(): void
    {
        $partitions = $this->partitionsScannedBy(fn(AuditEntryRepository $entries): array => $entries->newestOlderThan($this->tenant, new AuditEntryFilter(), null, 51));

        self::assertContains(self::partitionOf(0), $partitions);
        self::assertContains(self::partitionOf(1), $partitions);
    }

    public function testTheNextPageLeavesOutTheMonthsAfterItsCursor(): void
    {
        $position = new AuditEntryPosition(StoredAuditEntries::month()->modify('+1 hour'), new Ulid());

        $partitions = $this->partitionsScannedBy(fn(AuditEntryRepository $entries): array => $entries->newestOlderThan($this->tenant, new AuditEntryFilter(), $position, 51));

        self::assertContains(self::partitionOf(0), $partitions);
        self::assertNotContains(self::partitionOf(1), $partitions);
    }

    public function testThePreviousPageLeavesOutTheMonthsBeforeItsCursor(): void
    {
        $position = new AuditEntryPosition(StoredAuditEntries::month(1)->modify('+1 hour'), new Ulid());

        $partitions = $this->partitionsScannedBy(fn(AuditEntryRepository $entries): array => $entries->oldestNewerThan($this->tenant, new AuditEntryFilter(), $position, 51));

        self::assertSame([self::partitionOf(1)], $partitions);
    }

    /**
     * The partitions in the plan of the query that $read runs, explained with its parameters in the tenant transaction.
     *
     * @param callable(AuditEntryRepository): array<mixed> $read
     *
     * @return list<string>
     */
    private function partitionsScannedBy(callable $read): array
    {
        $entries = $this->service(AuditEntryRepository::class);
        $connection = $this->service(Connection::class);

        return $this->service(TenantTransaction::class)->run(function () use ($read, $entries, $connection): array {
            $read($entries);
            [$sql, $params, $types] = $this->lastQuery();
            $plan = $connection->fetchOne('EXPLAIN (FORMAT JSON) ' . $sql, $params, $types);
            self::assertIsString($plan);
            $nodes = json_decode($plan, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($nodes);
            $relations = [];
            array_walk_recursive($nodes, static function (mixed $value, int|string $key) use (&$relations): void {
                if ('Relation Name' === $key && is_string($value)) {
                    $relations[] = $value;
                }
            });
            sort($relations);

            return array_values(array_unique($relations));
        });
    }

    /**
     * The SQL, the parameters and their types of the last query of the audit log.
     *
     * @return array{string, list<mixed>, list<ParameterType>}
     */
    private function lastQuery(): array
    {
        $queries = $this->service(DebugDataHolder::class, 'doctrine.debug_data_holder')->getData()['default'] ?? [];
        self::assertIsArray($queries);
        $last = null;
        foreach ($queries as $query) {
            $sql = is_array($query) ? $query['sql'] ?? null : null;
            if (is_string($sql) && str_starts_with($sql, 'SELECT') && str_contains($sql, 'audit_entry')) {
                $last = $query;
            }
        }
        self::assertIsArray($last, 'the repository ran a query of the audit log');
        $sql = $last['sql'] ?? null;
        $params = $last['params'] ?? null;
        $types = $last['types'] ?? null;
        self::assertIsString($sql);
        self::assertIsList($params);
        self::assertIsList($types);
        self::assertContainsOnlyInstancesOf(ParameterType::class, $types);

        return [$sql, $params, $types];
    }

    private static function partitionOf(int $months): string
    {
        return 'audit_entry_' . StoredAuditEntries::month($months)->format('Y_m');
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class, ?string $id = null): object
    {
        $service = self::getContainer()->get($id ?? $class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
