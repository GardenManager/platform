<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\Command\GrantOrganizationAdminCommandHandler;
use GardenManager\Identity\Tenancy\Domain\Policy\LastAdminPolicy;
use GardenManager\Identity\Tenancy\Infrastructure\Messaging\OutboxTenancyEvents;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\ApiRequests;
use GardenManager\Identity\Tests\Fixture\Http\ConcurrentCallers;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\SelfSignUp;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\Testing\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Two requests that change the admins of one organization at the same time, each in a process of its own: a lock of
 * the organization table, which conflicts with the lock for update of the organization that both commands take, holds
 * both requests until this test releases them.
 */
#[CoversClass(LastAdminPolicy::class)]
#[CoversClass(GrantOrganizationAdminCommandHandler::class)]
final class ConcurrentOrganizationAdminTest extends WebTestCase
{
    use ApiRequests;
    use ConcurrentCallers;
    use RecordsSpans;
    use SelfSignUp;

    private KernelBrowser $client;
    private string $alice;
    private string $bob;
    private string $organizationId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->alice = Uuid::v4()->toRfc4122();
        $this->bob = Uuid::v4()->toRfc4122();
        $alice = self::token($this->alice);
        self::startSession($this->client, $alice);
        self::startSession($this->client, self::token($this->bob));
        $organization = self::createOrganization($this->client, $alice);
        self::assertIsString($organization['id'] ?? null);
        $this->organizationId = $organization['id'];
    }

    public function testTwoAdminsWhoRevokeTheirOwnAdminAtTheSameTimeLeaveExactlyOneAdmin(): void
    {
        self::call($this->client, 'PUT', $this->admin(self::principalIdOf($this->bob)->toRfc4122()), self::token($this->alice));
        self::assertResponseStatusCodeSame(204);
        $admins = [self::principalIdOf($this->alice)->toRfc4122(), self::principalIdOf($this->bob)->toRfc4122()];

        $answers = $this->concurrently($this->admin('{principal}'), [$this->alice, $this->bob], 'DELETE');

        $statuses = array_column($answers, 'status');
        sort($statuses);
        self::assertSame([204, 409], $statuses, implode("\n", array_column($answers, 'output')));
        $stayed = [];
        foreach ($answers as $index => $answer) {
            if (409 === $answer['status']) {
                self::assertSame('organization-last-admin', $answer['body']['type'] ?? null);
                $stayed[] = $admins[$index] ?? '';
            }
        }
        self::assertSame($stayed, TenancyRows::adminsOf(Ulid::fromString($this->organizationId)->toRfc4122()));
        foreach ($admins as $admin) {
            self::assertSame(in_array($admin, $stayed, true), TupleReads::holds(self::getContainer(), 'user:' . $admin, 'admin', 'organization:' . $this->organizationId));
        }
    }

    public function testTheSameGrantTwiceAtTheSameTimeAddsOneAdmin(): void
    {
        $bob = self::principalIdOf($this->bob)->toRfc4122();

        $answers = $this->concurrently($this->admin($bob), [$this->alice, $this->alice], 'PUT');

        self::assertSame([204, 204], array_column($answers, 'status'), implode("\n", array_column($answers, 'output')));
        self::assertSame([self::principalIdOf($this->alice)->toRfc4122(), $bob], TenancyRows::adminsOf(Ulid::fromString($this->organizationId)->toRfc4122()));
        self::assertSame([OutboxTenancyEvents::ORGANIZATION_CREATED, OutboxTenancyEvents::ORGANIZATION_ADMIN_GRANTED], array_column(TenancyRows::eventsOf(self::principalIdOf($this->alice), 'identity.events.v1'), 'type'));
        self::assertTrue(TupleReads::holds(self::getContainer(), 'user:' . $bob, 'admin', 'organization:' . $this->organizationId));
    }

    /**
     * @param non-empty-list<string> $subjects
     *
     * @return list<array{status: int, replayed: string|null, body: array<array-key, mixed>, output: string}>
     */
    private function concurrently(string $path, array $subjects, string $method): array
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(TenantTransaction::class, $transaction);

        return self::race(
            $connection,
            $transaction,
            static fn(Connection $connection): int|string => $connection->executeStatement('LOCK TABLE organization IN EXCLUSIVE MODE'),
            $path,
            $subjects,
            ['{}'],
            method: $method,
        );
    }

    private function admin(string $userId): string
    {
        return sprintf('/v1/organizations/%s/admins/%s', $this->organizationId, $userId);
    }

    /**
     * An access token of the subject with a verified email, who may create organizations.
     */
    private static function token(string $subject): string
    {
        return StubOidcProvider::accessToken($subject, ['email' => 'jo@example.com', 'email_verified' => true]);
    }
}
