<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Persistence\System\SystemConnection;
use LogicException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The tuples that the rows of every tenant and organization grant, read across tenants on the system connection for
 * the reconcile.
 */
final readonly class SystemAccessGrants
{
    public function __construct(
        private SystemConnection $connection,
    ) {}

    /**
     * @return array<string, list<TupleKey>> the tuples by their object
     */
    public function all(): array
    {
        $grants = [];
        $add = static function (TupleKey $tuple) use (&$grants): void {
            $grants[$tuple->object][] = $tuple;
        };
        foreach ($this->rows('tenant', 'tenant_id', 'organization_id') as $row) {
            $add(TenancyTuples::ofTenant(Ulid::fromString(self::text($row, 'tenant_id')), Ulid::fromString(self::text($row, 'organization_id'))));
        }
        foreach ($this->rows('membership', 'tenant_id', 'user_id', 'role') as $row) {
            $add(TenancyTuples::ofMembership(Ulid::fromString(self::text($row, 'tenant_id')), Uuid::fromString(self::text($row, 'user_id')), MembershipRole::from(self::text($row, 'role'))));
        }
        foreach ($this->rows('organization_admin', 'organization_id', 'user_id') as $row) {
            $add(TenancyTuples::ofOrganizationAdmin(Ulid::fromString(self::text($row, 'organization_id')), Uuid::fromString(self::text($row, 'user_id'))));
        }

        return $grants;
    }

    /**
     * @return iterable<array<string, mixed>>
     */
    private function rows(string $table, string ...$columns): iterable
    {
        return $this->connection->createQueryBuilder()->select(...$columns)->from($table)->executeQuery()->iterateAssociative();
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        return is_string($value) ? $value : throw new LogicException(sprintf('The column %s of a row is not text.', $column));
    }
}
