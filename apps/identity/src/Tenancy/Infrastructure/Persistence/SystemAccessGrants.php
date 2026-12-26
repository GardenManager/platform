<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\MembershipRole;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Persistence\System\SystemConnection;
use LogicException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The tuples that the rows of the cell and of every tenant and organization grant, read across tenants on the system connection for
 * the reconcile. The rows of a tenant whose status grants no access, such as a suspended one, grant nothing.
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
        $tenants = $this->connection->createQueryBuilder()->select('t.tenant_id', 't.organization_id')->from('tenant', 't')->where('t.status IN (:granting)');
        foreach (self::granting($tenants)->executeQuery()->iterateAssociative() as $row) {
            $add(TenancyTuples::ofTenant(Ulid::fromString(self::text($row, 'tenant_id')), Ulid::fromString(self::text($row, 'organization_id'))));
        }
        foreach ($this->tenantRows('membership', 'tenant_id', 'user_id', 'role') as $row) {
            $add(TenancyTuples::ofMembership(Ulid::fromString(self::text($row, 'tenant_id')), Uuid::fromString(self::text($row, 'user_id')), MembershipRole::from(self::text($row, 'role'))));
        }
        foreach ($this->tenantRows('role', 'tenant_id', 'id', 'default_role', 'permissions') as $row) {
            $tenantId = Ulid::fromString(self::text($row, 'tenant_id'));
            $roleId = Ulid::fromString(self::text($row, 'id'));
            $add(TenancyTuples::tenantOfRole($tenantId, $roleId));
            array_map($add, TenancyTuples::rolePermissions($tenantId, $roleId, self::permissions($row)));
        }
        foreach ($this->tenantRows('tenant_group', 'tenant_id', 'id') as $row) {
            $add(TenancyTuples::tenantOfGroup(Ulid::fromString(self::text($row, 'tenant_id')), Ulid::fromString(self::text($row, 'id'))));
        }
        $members = $this->connection->createQueryBuilder()
            ->select('g.tenant_id', 'g.group_id', 'm.user_id')
            ->from('group_member', 'g')
            ->join('g', 'membership', 'm', 'm.tenant_id = g.tenant_id AND m.id = g.membership_id')
            ->join('g', 'tenant', 't', 't.tenant_id = g.tenant_id AND t.status IN (:granting)');
        foreach (self::granting($members)->executeQuery()->iterateAssociative() as $row) {
            $add(TenancyTuples::ofGroupMember(Ulid::fromString(self::text($row, 'tenant_id')), Ulid::fromString(self::text($row, 'group_id')), Uuid::fromString(self::text($row, 'user_id'))));
        }
        $assignments = $this->connection->createQueryBuilder()
            ->select('a.tenant_id', 'a.role_id', 'a.group_id', 'm.user_id')
            ->from('role_assignment', 'a')
            ->join('a', 'tenant', 't', 't.tenant_id = a.tenant_id AND t.status IN (:granting)')
            ->leftJoin('a', 'membership', 'm', 'm.tenant_id = a.membership_tenant_id AND m.id = a.membership_id');
        foreach (self::granting($assignments)->executeQuery()->iterateAssociative() as $row) {
            $assignee = null === ($row['group_id'] ?? null) ? Uuid::fromString(self::text($row, 'user_id')) : Ulid::fromString(self::text($row, 'group_id'));
            $add(TenancyTuples::ofRoleAssignment(Ulid::fromString(self::text($row, 'tenant_id')), Ulid::fromString(self::text($row, 'role_id')), $assignee));
        }
        foreach ($this->rows('organization_admin', 'organization_id', 'user_id') as $row) {
            $add(TenancyTuples::ofOrganizationAdmin(Ulid::fromString(self::text($row, 'organization_id')), Uuid::fromString(self::text($row, 'user_id'))));
        }
        foreach ($this->rows('cell_bootstrap', 'cell_namespace', 'operator_id') as $row) {
            if (null !== ($row['operator_id'] ?? null)) {
                $add(TenancyTuples::ofCellOperator(Uuid::fromString(self::text($row, 'cell_namespace')), Uuid::fromString(self::text($row, 'operator_id'))));
            }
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
     * The rows of a table of the tenants whose status grants access.
     *
     * @return iterable<array<string, mixed>>
     */
    private function tenantRows(string $table, string ...$columns): iterable
    {
        $query = $this->connection->createQueryBuilder()
            ->select(...array_map(static fn(string $column): string => 'r.' . $column, $columns))
            ->from($table, 'r')
            ->join('r', 'tenant', 't', 't.tenant_id = r.tenant_id AND t.status IN (:granting)');

        return self::granting($query)->executeQuery()->iterateAssociative();
    }

    private static function granting(QueryBuilder $query): QueryBuilder
    {
        $statuses = array_filter(TenantStatus::cases(), static fn(TenantStatus $status): bool => $status->grantsAccess());

        return $query->setParameter('granting', array_column($statuses, 'value'), ArrayParameterType::STRING);
    }

    /**
     * The permissions of a row of the table role, as Role::permissions() gives them.
     *
     * @param array<string, mixed> $row
     *
     * @return list<RolePermission>
     */
    private static function permissions(array $row): array
    {
        if (null !== ($row['default_role'] ?? null)) {
            return DefaultRole::from(self::text($row, 'default_role'))->permissions();
        }
        $permissions = json_decode(self::text($row, 'permissions'), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($permissions)) {
            throw new LogicException('The permissions of a role are no list.');
        }

        return array_map(
            static fn(mixed $permission): RolePermission => is_string($permission) ? RolePermission::from($permission) : throw new LogicException('A permission of a role is not text.'),
            array_values($permissions),
        );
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
