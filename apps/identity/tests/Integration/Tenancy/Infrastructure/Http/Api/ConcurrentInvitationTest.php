<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\Command\CreateInvitationCommandHandler;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\InvitationEmailCommands;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Two requests that invite one address to a tenant at the same time, each in a process of its own: a lock of the tenant
 * table, which conflicts with the lock for update of the tenant that the command takes, holds both requests until this
 * test releases them.
 */
#[CoversClass(CreateInvitationCommandHandler::class)]
final class ConcurrentInvitationTest extends WebTestCase
{
    use ApiRequests;
    use ConcurrentCallers;
    use RecordsSpans;

    public function testOfTwoInvitationsOfOneAddressAtTheSameTimeTheSecondIsRefusedAndOneEmailIsSent(): void
    {
        $client = self::createClient();
        $subject = Uuid::v4()->toRfc4122();
        $token = StubOidcProvider::accessToken($subject);
        self::startSession($client, $token);
        $owner = AuthorizationTuples::principalOf($token);
        $tenant = StoredTenants::create(self::getContainer(), owner: $owner);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(TenantTransaction::class, $transaction);

        $answers = self::race(
            $connection,
            $transaction,
            static fn(Connection $connection): int|string => $connection->executeStatement('LOCK TABLE tenant IN EXCLUSIVE MODE'),
            sprintf('/v1/tenants/%s/invitations', $tenant),
            [$subject, $subject],
            ['{}', '{"email":"jo@example.com"}'],
        );

        $statuses = array_column($answers, 'status');
        sort($statuses);
        self::assertSame([201, 409], $statuses, implode("\n", array_column($answers, 'output')));
        self::assertContains('invitation-already-open', array_map(static fn(array $answer): mixed => $answer['body']['type'] ?? null, $answers));
        self::assertCount(1, TenancyRows::invitationsOf($tenant));
        self::assertCount(1, InvitationEmailCommands::of($owner));
    }
}
