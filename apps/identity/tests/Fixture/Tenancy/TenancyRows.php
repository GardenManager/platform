<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Assert;
use Symfony\Component\Uid\Uuid;

/**
 * The organizations and their admins, tenants, memberships and outbox events of identity_test as its system role reads
 * them, past row-level security, for the tests that count what a request created, and the removals that the tests of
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

    public static function organizations(): int
    {
        return self::count('organization');
    }

    /**
     * The outbox events whose actor is the user $principalId, of the topic $topic or of every topic, in the order they
     * were written.
     *
     * @return list<array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string}>
     */
    public static function eventsOf(Uuid $principalId, ?string $topic = null): array
    {
        /** @var list<array{tenant_id: ?string, aggregatetype: string, aggregateid: string, aggregate_version: int, type: string, topic: string, traceparent: string, payload: string}> */
        return self::read(
            "SELECT tenant_id, aggregatetype, aggregateid, aggregate_version, type, topic, traceparent, payload FROM outbox WHERE payload->>'actor' = ? AND topic = coalesce(?, topic) ORDER BY position",
            ['user:' . $principalId->toRfc4122(), $topic],
        );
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
     * Deletes the membership of the user in the tenant, as a removal that a later story adds would.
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
        $url = $_SERVER['DATABASE_URL'] ?? null;
        Assert::assertIsString($url);
        $system = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse(str_replace('//identity_app:', '//identity_system:', $url)));
        try {
            return $system->fetchAllAssociative($sql, $parameters);
        } finally {
            $system->close();
        }
    }
}
