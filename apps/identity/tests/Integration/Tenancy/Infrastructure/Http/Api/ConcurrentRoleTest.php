<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\Command\CreateRoleCommandHandler;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Two requests that create a role of one name in a tenant at the same time, each in a process of its own: a lock of the
 * tenant table, which conflicts with the lock for update of the tenant that the command takes, holds both requests
 * until this test releases them.
 */
#[CoversClass(CreateRoleCommandHandler::class)]
final class ConcurrentRoleTest extends WebTestCase
{
    use ApiRequests;
    use ConcurrentCallers;
    use RecordsSpans;

    public function testOfTwoRolesOfOneNameCreatedAtTheSameTimeTheSecondIsRefused(): void
    {
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $token = StubOidcProvider::accessToken($subject, ['email' => 'jo@example.com', 'email_verified' => true]);
        self::startSession($client, $token);
        $organization = self::createOrganization($client, $token);
        self::assertIsString($organization['id'] ?? null);
        $tenant = self::createTenant($client, $token, $organization['id']);
        self::assertIsString($tenant['id'] ?? null);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(TenantTransaction::class, $transaction);

        $answers = self::race(
            $connection,
            $transaction,
            static fn(Connection $connection): int|string => $connection->executeStatement('LOCK TABLE tenant IN EXCLUSIVE MODE'),
            sprintf('/v1/tenants/%s/roles', $tenant['id']),
            [$subject, $subject],
            ['{}', '{"name":"Volunteers"}'],
        );

        $statuses = array_column($answers, 'status');
        sort($statuses);
        self::assertSame([201, 409], $statuses, implode("\n", array_column($answers, 'output')));
        self::assertContains('role-name-taken', array_map(static fn(array $answer): mixed => $answer['body']['type'] ?? null, $answers));
        self::assertSame([null, null, 'Volunteers'], array_column(TenancyRows::rolesOf(Ulid::fromString($tenant['id'])->toRfc4122()), 'name'));
    }
}
