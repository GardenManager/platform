<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\Command\AddGroupMemberCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\CreateGroupCommandHandler;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Two requests that change the groups of a tenant at the same time, each in a process of its own: a lock of the table
 * whose row their command locks first holds both requests until this test releases them.
 */
#[CoversClass(AddGroupMemberCommandHandler::class)]
#[CoversClass(CreateGroupCommandHandler::class)]
final class ConcurrentGroupTest extends WebTestCase
{
    use ApiRequests;
    use ConcurrentCallers;
    use RecordsSpans;

    public function testOfTwoGroupsOfOneNameCreatedAtTheSameTimeTheSecondIsRefused(): void
    {
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $token = StubOidcProvider::accessToken($subject, ['email' => 'jo@example.com', 'email_verified' => true]);
        self::startSession($client, $token);
        $organization = self::createOrganization($client, $token);
        self::assertIsString($organization['id'] ?? null);
        $tenant = self::createTenant($client, $token, $organization['id']);
        self::assertIsString($tenant['id'] ?? null);
        [$connection, $transaction] = $this->database();

        $answers = self::race(
            $connection,
            $transaction,
            static fn(Connection $connection): int|string => $connection->executeStatement('LOCK TABLE tenant IN EXCLUSIVE MODE'),
            sprintf('/v1/tenants/%s/groups', $tenant['id']),
            [$subject, $subject],
            ['{}', '{"name":"Pruners"}'],
        );

        $statuses = array_column($answers, 'status');
        sort($statuses);
        self::assertSame([201, 409], $statuses, implode("\n", array_column($answers, 'output')));
        self::assertContains('group-name-taken', array_map(static fn(array $answer): mixed => $answer['body']['type'] ?? null, $answers));
        self::assertSame(['Pruners'], array_column(TenancyRows::groupsOf(Ulid::fromString($tenant['id'])), 'name'));
    }

    public function testAMemberAddedTwiceAtTheSameTimeIsInTheGroupOnce(): void
    {
        $subject = Uuid::v4()->toRfc4122();
        $owner = AuthorizationTuples::principalOf(StubOidcProvider::accessToken($subject));
        $tenant = StoredTenants::create(self::getContainer(), owner: $owner);
        $group = StoredTenants::addGroup(self::getContainer(), $tenant, 'Pruners');
        [$connection, $transaction] = $this->database();

        $answers = self::race(
            $connection,
            $transaction,
            static fn(Connection $connection): int|string => $connection->executeStatement('LOCK TABLE tenant_group IN EXCLUSIVE MODE'),
            sprintf('/v1/tenants/%s/groups/%s/members/%s', $tenant, $group, $owner->toRfc4122()),
            [$subject, $subject],
            ['{}'],
            method: 'PUT',
        );

        self::assertSame([204, 204], array_column($answers, 'status'), implode("\n", array_column($answers, 'output')));
        self::assertSame([$owner->toRfc4122()], TenancyRows::groupMembersOf((string) $group));
        self::assertSame([[1, 2]], array_map(static fn(array $row): array => [$row['member_count'], $row['version']], TenancyRows::groupsOf($tenant)));
    }

    public function testAUserWhoStopsBeingAMemberWhileTheyAreAddedIsNotInTheGroup(): void
    {
        [$subject, $tenant, $group] = $this->ownedGroup();
        $leaving = AuthorizationTuples::principalOf(StubOidcProvider::accessToken(Uuid::v4()->toRfc4122()));
        StoredTenants::addMember(self::getContainer(), $tenant, $leaving);

        [$blocked, $answer] = $this->whileInTheTenant(
            $tenant,
            static fn(Connection $connection): int|string => $connection->delete('membership', ['user_id' => $leaving->toRfc4122()]),
            [sprintf('/v1/tenants/%s/groups/%s/members/%s', $tenant, $group, $leaving->toRfc4122()), $subject],
        );

        self::assertSame([1, 404, 'membership-not-found'], [$blocked, $answer['status'], $answer['body']['type'] ?? null], $answer['output']);
        self::assertSame([], TenancyRows::groupMembersOf((string) $group));
    }

    public function testAnAdditionThatWaitsForTheTenantHoldsNoLockOfTheGroup(): void
    {
        [$subject, $tenant, $group] = $this->ownedGroup();
        $owner = AuthorizationTuples::principalOf(StubOidcProvider::accessToken($subject))->toRfc4122();
        $locked = null;

        [$blocked, $answer] = $this->whileInTheTenant(
            $tenant,
            static fn(Connection $connection): mixed => $connection->fetchOne('SELECT tenant_id FROM tenant FOR UPDATE'),
            [sprintf('/v1/tenants/%s/groups/%s/members/%s', $tenant, $group, $owner), $subject],
            static function (Connection $connection) use (&$locked): void {
                $locked = $connection->fetchOne('SELECT id FROM tenant_group FOR UPDATE NOWAIT');
            },
        );

        self::assertSame([1, 204], [$blocked, $answer['status']], $answer['output']);
        self::assertSame($group->toRfc4122(), $locked, 'A command that holds the tenant gets the group, as a change of its name does.');
    }

    public function testAnAdditionByHandWritesItsTupleHoweverLongAnotherCommandHoldsTheMember(): void
    {
        [$subject, $tenant] = $this->ownedGroup();
        $owner = AuthorizationTuples::principalOf(StubOidcProvider::accessToken($subject));
        $group = StoredTenants::addGroup(self::getContainer(), $tenant, 'Waterers', $owner);

        [$blocked, $answer] = $this->whileInTheTenant(
            $tenant,
            static fn(Connection $connection): mixed => $connection->fetchOne('SELECT id FROM group_member FOR UPDATE'),
            [sprintf('/v1/tenants/%s/groups/%s/members/%s', $tenant, $group, $owner->toRfc4122()), $subject],
            static function (): void {
                usleep(1_000_000);
            },
        );

        self::assertSame([1, 204], [$blocked, $answer['status']], $answer['output']);
        self::assertTrue(TupleReads::holds(self::getContainer(), 'user:' . $owner->toRfc4122(), 'member', sprintf('group:%s/%s', $tenant, $group)));
    }

    /**
     * Holds what $lock locks in a transaction inside the tenant until a PUT waits for it, then runs $meanwhile and
     * commits.
     *
     * @param callable(Connection): mixed      $lock
     * @param array{string, string}            $request   its path and the subject of its user
     * @param (callable(Connection): void)|null $meanwhile
     *
     * @return array{int, array{status: int, replayed: string|null, body: array<array-key, mixed>, output: string}} how many requests waited, and the answer
     */
    private function whileInTheTenant(Ulid $tenant, callable $lock, array $request, ?callable $meanwhile = null): array
    {
        [$connection, $transaction] = $this->database();
        $context = self::getContainer()->get(TenantContext::class);
        self::assertInstanceOf(TenantContext::class, $context);
        $context->reset();
        $context->enter($tenant);
        $transaction->begin();
        try {
            $lock($connection);
            $caller = self::start(['PUT', ...$request, '0', '{}'], null);
            $blocked = self::blocked($connection, 1);
            if (null !== $meanwhile) {
                $meanwhile($connection);
            }
        } finally {
            $transaction->commit();
            $context->reset();
        }

        return [$blocked, self::finish($caller)];
    }

    /**
     * @return array{string, Ulid, Ulid} the subject of the owner of a new tenant, the tenant and a group without members
     */
    private function ownedGroup(): array
    {
        $subject = Uuid::v4()->toRfc4122();
        $tenant = StoredTenants::create(self::getContainer(), owner: AuthorizationTuples::principalOf(StubOidcProvider::accessToken($subject)));

        return [$subject, $tenant, StoredTenants::addGroup(self::getContainer(), $tenant, 'Pruners')];
    }

    /**
     * @return array{Connection, TenantTransaction}
     */
    private function database(): array
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(TenantTransaction::class, $transaction);

        return [$connection, $transaction];
    }
}
