<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\Command\AddGroupMemberCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\CreateGroupCommandHandler;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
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
