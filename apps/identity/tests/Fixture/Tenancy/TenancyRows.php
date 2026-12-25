<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Assert;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The organizations and their admins, tenants, memberships, roles, groups, invitations and outbox events of identity_test as its
 * system role reads them, past row-level security, for the tests that count what a request created, and the removals that the tests of
 * the authorization tuples make.
 */
final class TenancyRows
{
    /**
     * @return list<array{id: string, name: string}>
     */
    public static function personalOrganizationsOf(Uuid $principalId): array
    {
        /** @var list<array{id: string, name: string}> */
        return self::read('SELECT id, name FROM organization WHERE personal_principal_id = ?', [$principalId->toRfc4122()]);
    }

    /**
     * @return list<array{tenant_id: string, name: string, status: string}>
     */
    public static function tenantsOf(string $organizationId): array
    {
        /** @var list<array{tenant_id: string, name: string, status: string}> */
        return self::read('SELECT tenant_id, name, status FROM tenant WHERE organization_id = ?', [$organizationId]);
    }

    /**
     * @return list<array{organization_id: string}>
     */
    public static function organizationOf(Ulid $tenantId): array
    {
        /** @var list<array{organization_id: string}> */
        return self::read('SELECT organization_id FROM tenant WHERE tenant_id = ?', [$tenantId->toRfc4122()]);
    }

    public static function organizationsNamed(string $name): int
    {
        $count = self::read('SELECT count(*) AS count FROM organization WHERE name = ?', [$name])[0]['count'] ?? null;
        Assert::assertIsInt($count);

        return $count;
    }

    /**
     * @return list<array{user_id: string, role: string}>
     */
    public static function membershipsOf(string $tenantId): array
    {
        /** @var list<array{user_id: string, role: string}> */
        return self::read('SELECT user_id, role FROM membership WHERE tenant_id = ? ORDER BY id', [$tenantId]);
    }

    /**
     * @return list<array{id: string, default_role: ?string, name: ?string, permissions: ?string, version: int}> in the order of their ids
     */
    public static function rolesOf(string $tenantId): array
    {
        /** @var list<array{id: string, default_role: ?string, name: ?string, permissions: ?string, version: int}> */
        return self::read('SELECT id, default_role, name, permissions, version FROM role WHERE tenant_id = ? ORDER BY id', [$tenantId]);
    }

    /**
     * @return list<array{id: string, name: string, description: string, member_count: int, version: int}> in the order of their ids
     */
    public static function groupsOf(Ulid $tenantId): array
    {
        /** @var list<array{id: string, name: string, description: string, member_count: int, version: int}> */
        return self::read('SELECT id, name, description, member_count, version FROM tenant_group WHERE tenant_id = ? ORDER BY id', [$tenantId->toRfc4122()]);
    }

    /**
     * @return list<string> the principal ids of the users in the group, in the order they joined it
     */
    public static function groupMembersOf(string $groupId): array
    {
        /** @var list<string> */
        return array_column(self::read('SELECT m.user_id FROM group_member g JOIN membership m ON m.tenant_id = g.tenant_id AND m.id = g.membership_id WHERE g.group_id = ? ORDER BY g.id', [Ulid::fromString($groupId)->toRfc4122()]), 'user_id');
    }

    /**
     * @return array<string, string> `manual` or `claim` by the principal id of each user in the group, in the order they joined it
     */
    public static function originsOf(Ulid $groupId): array
    {
        /** @var array<string, string> */
        return array_column(self::read('SELECT m.user_id, g.origin FROM group_member g JOIN membership m ON m.tenant_id = g.tenant_id AND m.id = g.membership_id WHERE g.group_id = ? ORDER BY g.id', [$groupId->toRfc4122()]), 'origin', 'user_id');
    }

    /**
     * Runs $work while another session holds the row of the group, or those of its members, for 20 seconds at most.
     *
     * @param callable(): void $work
     */
    public static function whileLocked(Ulid $groupId, callable $work, bool $members = false): void
    {
        $system = self::system();
        $system->executeStatement("SET idle_in_transaction_session_timeout = '20s'");
        $system->beginTransaction();
        try {
            $system->fetchOne($members ? 'SELECT id FROM group_member WHERE group_id = ? FOR UPDATE' : 'SELECT id FROM tenant_group WHERE id = ? FOR UPDATE', [$groupId->toRfc4122()]);
            $work();
        } finally {
            $system->close();
        }
    }

    /**
     * Lets the group count as many members as a group may have.
     */
    public static function fill(Ulid $groupId): void
    {
        self::read('UPDATE tenant_group SET member_count = 1000 WHERE id = ? RETURNING id', [$groupId->toRfc4122()]);
    }

    /**
     * @return list<string> the principal ids of the members and the ids of the groups, as canonical ULIDs, that the role is
     *                      assigned to, in the order of the assignments
     */
    public static function assigneesOf(Ulid $roleId): array
    {
        $rows = self::read('SELECT m.user_id, a.group_id FROM role_assignment a LEFT JOIN membership m ON m.tenant_id = a.membership_tenant_id AND m.id = a.membership_id WHERE a.role_id = ? ORDER BY a.id', [$roleId->toRfc4122()]);

        return array_map(static function (array $row): string {
            $assignee = $row['user_id'] ?? null;
            $group = $row['group_id'] ?? null;
            if (is_string($group)) {
                return Ulid::fromString($group)->toBase32();
            }
            Assert::assertIsString($assignee);

            return $assignee;
        }, $rows);
    }

    /**
     * Assigns the role to that many new groups without members, without tuples.
     */
    public static function assignToNewGroups(Ulid $tenantId, Ulid $roleId, int $count): void
    {
        self::read(
            <<<'SQL'
                WITH groups AS (
                    INSERT INTO tenant_group (tenant_id, id, name, description, member_count, version, created_at, updated_at)
                    SELECT ?, gen_random_uuid(), 'Group ' || n, '', 0, 1, now(), now() FROM generate_series(1, ?::int) n
                    RETURNING tenant_id, id
                )
                INSERT INTO role_assignment (tenant_id, id, role_id, group_tenant_id, group_id, created_at)
                SELECT tenant_id, gen_random_uuid(), ?, tenant_id, id, now() FROM groups
                SQL,
            [$tenantId->toRfc4122(), (string) $count, $roleId->toRfc4122()],
        );
    }

    /**
     * Deletes the assignment, as another command that takes the role back would.
     */
    public static function removeAssignment(Ulid $assignmentId): void
    {
        self::read('DELETE FROM role_assignment WHERE id = ? RETURNING id', [$assignmentId->toRfc4122()]);
    }

    /**
     * The default roles of a tenant that a command created, which has no other role.
     *
     * @return array{administrator: string, auditor: string} their ids as canonical ULIDs
     */
    public static function defaultRolesOf(Ulid $tenantId): array
    {
        $roles = self::rolesOf($tenantId->toRfc4122());
        Assert::assertSame([['administrator', null, null], ['auditor', null, null]], array_map(static fn(array $role): array => [$role['default_role'], $role['name'], $role['permissions']], $roles));
        Assert::assertCount(2, $roles);

        return ['administrator' => Ulid::fromString($roles[0]['id'])->toBase32(), 'auditor' => Ulid::fromString($roles[1]['id'])->toBase32()];
    }

    /**
     * @return list<string> the principal ids of the admins of the organization, in the order of their rows
     */
    public static function adminsOf(string $organizationId): array
    {
        /** @var list<string> */
        return array_column(self::read('SELECT user_id FROM organization_admin WHERE organization_id = ? ORDER BY id', [$organizationId]), 'user_id');
    }

    public static function memberships(): int
    {
        return self::count('membership');
    }

    /**
     * @return int how many workflows wait for their start for the tenant, by its id in RFC 4122 form
     */
    public static function startsOf(string $tenantId): int
    {
        return count(self::read('SELECT id FROM workflow_start WHERE tenant_id = ?', [$tenantId]));
    }

    /**
     * @return list<string> the ids of the workflows that commands asked for in the tenant, in order
     */
    public static function workflowsOf(Ulid $tenantId): array
    {
        /** @var list<string> */
        return array_column(self::read('SELECT workflow_id FROM workflow_start WHERE tenant_id = ? ORDER BY position', [$tenantId->toRfc4122()]), 'workflow_id');
    }

    /**
     * @return list<array{run_id: string, activity_id: string, activity_type: string, result: string}> the activities that
     *                      did their work in the tenant, in order
     */
    public static function activitiesOf(Ulid $tenantId): array
    {
        /** @var list<array{run_id: string, activity_id: string, activity_type: string, result: string}> */
        return self::read('SELECT run_id, activity_id, activity_type, result FROM activity_execution WHERE tenant_id = ? ORDER BY recorded_at, id', [$tenantId->toRfc4122()]);
    }

    public static function organizations(): int
    {
        return self::count('organization');
    }

    /**
     * The outbox events whose actor is the user $principalId or a service for that user, of the topic $topic or of every topic and of the tenant
     * $tenantId or of every one and none, in the order they were written.
     *
     * @return list<array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string}>
     */
    public static function eventsOf(Uuid $principalId, ?string $topic = null, ?Ulid $tenantId = null): array
    {
        /** @var list<array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string}> */
        return self::read(
            "SELECT tenant_id, aggregatetype, aggregateid, aggregate_version, type, topic, traceparent, payload FROM outbox WHERE ? IN (payload->>'actor', payload->>'onbehalfof') AND topic = coalesce(?, topic) AND (?::uuid IS NULL OR tenant_id = ?::uuid) ORDER BY position",
            ['user:' . $principalId->toRfc4122(), $topic, $tenantId?->toRfc4122(), $tenantId?->toRfc4122()],
        );
    }

    /**
     * The data changes of the cell in the outbox whose actor is the user, each as its action and resource type, in the
     * order they were written.
     *
     * @return list<string>
     */
    public static function cellChangesOf(Uuid $principalId): array
    {
        $rows = self::read("SELECT concat_ws(' ', payload#>>'{data,action}', payload#>>'{data,resourceType}') AS change FROM outbox WHERE payload->>'actor' = ? AND type = 'audit.cell-data.changed.v1' ORDER BY position", ['user:' . $principalId->toRfc4122()]);

        return array_map(static fn(array $row): string => is_string($row['change'] ?? null) ? $row['change'] : '', $rows);
    }

    /**
     * The outbox events of the tenant whose actor is the service, in the order they were written.
     *
     * @return list<array{type: string, payload: string}>
     */
    public static function eventsOfService(string $service, Ulid $tenantId): array
    {
        /** @var list<array{type: string, payload: string}> */
        return self::read("SELECT type, payload FROM outbox WHERE payload->>'actor' = ? AND tenant_id = ? ORDER BY position", ['service:' . $service, $tenantId->toRfc4122()]);
    }

    /**
     * @return list<array{id: string, email: ?string, token_hash: string, status: string, version: int}> in the order of their ids
     */
    public static function invitationsOf(Ulid $tenantId): array
    {
        /** @var list<array{id: string, email: ?string, token_hash: string, status: string, version: int}> */
        return self::read('SELECT id, email, token_hash, status, version FROM invitation WHERE tenant_id = ? ORDER BY id', [$tenantId->toRfc4122()]);
    }

    /**
     * Moves the expiry of the invitation into the past.
     */
    public static function expireInvitation(string $invitationId): void
    {
        self::read("UPDATE invitation SET expires_at = now() - interval '1 second' WHERE id = ? RETURNING id", [Ulid::fromString($invitationId)->toRfc4122()]);
    }

    /**
     * Runs $work while PostgreSQL refuses every outbox row of the application.
     */
    public static function withoutOutboxRows(callable $work): void
    {
        $url = $_SERVER['MIGRATIONS_DATABASE_URL'] ?? null;
        Assert::assertIsString($url);
        $owner = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $owner->executeStatement('REVOKE INSERT ON outbox FROM identity_app');
        try {
            $work();
        } finally {
            $owner->executeStatement('GRANT INSERT ON outbox TO identity_app');
            $owner->close();
        }
    }

    /**
     * Deletes the events of the tenant from the outbox and its workflows from the starts, as the relay and the starter do.
     */
    public static function publishOutboxOf(Ulid $tenantId): void
    {
        foreach (['outbox', 'workflow_start'] as $table) {
            self::read(sprintf('DELETE FROM %s WHERE tenant_id = ? RETURNING id', $table), [$tenantId->toRfc4122()]);
        }
    }

    /**
     * Every row of every table as JSON, by table.
     *
     * @return array<string, string>
     */
    public static function everything(): array
    {
        $tables = [];
        foreach (self::read("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename <> 'doctrine_migration_versions'") as $table) {
            Assert::assertIsString($table['tablename'] ?? null);
            $tables[$table['tablename']] = json_encode(self::read(sprintf('SELECT to_jsonb(t)::text AS row FROM %s t', $table['tablename'])), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        return $tables;
    }

    /**
     * Deletes the inbox rows of the events, as when the retention of the inbox passed them.
     */
    public static function forgetInbox(string ...$eventIds): void
    {
        foreach ($eventIds as $eventId) {
            self::read('DELETE FROM inbox WHERE id = ? RETURNING id', [$eventId]);
        }
    }

    /**
     * Deletes the membership of the user in the tenant alone, without its tuple and its event.
     */
    public static function removeMembership(string $tenantId, string $userId): void
    {
        self::read('DELETE FROM membership WHERE tenant_id = ? AND user_id = ? RETURNING id', [$tenantId, $userId]);
    }

    public static function tenants(): int
    {
        return self::count('tenant');
    }

    private static function count(string $table): int
    {
        $count = self::read(sprintf('SELECT count(*) AS count FROM %s', $table))[0]['count'] ?? null;
        Assert::assertIsInt($count);

        return $count;
    }

    /**
     * @param list<?string> $parameters
     *
     * @return list<array<string, mixed>>
     */
    private static function read(string $sql, array $parameters = []): array
    {
        $system = self::system();
        try {
            return $system->fetchAllAssociative($sql, $parameters);
        } finally {
            $system->close();
        }
    }

    private static function system(): Connection
    {
        $url = $_SERVER['DATABASE_URL'] ?? null;
        Assert::assertIsString($url);

        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse(str_replace('//identity_app:', '//identity_system:', $url)));
    }
}
