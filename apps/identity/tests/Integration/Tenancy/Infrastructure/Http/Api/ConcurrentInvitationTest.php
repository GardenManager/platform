<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\Command\CreateInvitationCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\ResendInvitationCommandHandler;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\InvitationEmailCommands;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Requests that invite an address to a tenant while another one invites it or its user joins, each in a process of its
 * own: a lock that conflicts with the lock for update of the tenant that the command takes holds the requests until this
 * test releases them.
 */
#[CoversClass(CreateInvitationCommandHandler::class)]
#[CoversClass(ResendInvitationCommandHandler::class)]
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

    #[TestWith([''])]
    #[TestWith(['/resend'])]
    public function testAnAddressWhoseUserJoinsMeanwhileIsRefusedOnceTheirMembershipIsCommitted(string $action): void
    {
        $client = self::createClient();
        [$subject, $guest] = [Uuid::v4()->toRfc4122(), Uuid::v4()->toRfc4122()];
        $token = StubOidcProvider::accessToken($subject);
        self::startSession($client, $token);
        self::startSession($client, StubOidcProvider::accessToken($guest, ['email' => 'jo@example.com']));
        $owner = AuthorizationTuples::principalOf($token);
        $tenant = StoredTenants::create(self::getContainer(), owner: $owner);
        $path = sprintf('/v1/tenants/%s/invitations', $tenant);
        if ('' !== $action) {
            $path .= '/' . StoredTenants::addInvitation(self::getContainer(), $tenant, $owner, 'jo@example.com', InvitationToken::generate()) . $action;
        }
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $transaction = self::getContainer()->get(TenantTransaction::class);
        $context = self::getContainer()->get(TenantContext::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(TenantContext::class, $context);
        $context->reset();
        $context->enter($tenant);

        $transaction->begin();
        try {
            // As the acceptance of another invitation does: the foreign key to the tenant locks its row.
            $connection->insert('membership', [
                'tenant_id' => $tenant->toRfc4122(),
                'id' => new Ulid()->toRfc4122(),
                'user_id' => AuthorizationTuples::principalOf(StubOidcProvider::accessToken($guest))->toRfc4122(),
                'role' => 'member',
                'created_at' => '2026-12-24 09:00:00+00',
            ]);
            $caller = self::start(['POST', $path, $subject, '0', '{}'], '' === $action ? '{"email":"jo@example.com"}' : null);
            $blocked = self::blocked($connection, 1);
        } finally {
            $transaction->commit();
        }
        $answer = self::finish($caller);

        self::assertSame([1, 409, 'invitee-already-member'], [$blocked, $answer['status'], $answer['body']['type'] ?? null], $answer['output']);
        self::assertSame([], InvitationEmailCommands::of($owner));
    }
}
