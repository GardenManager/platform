<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Http\Api;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\Command\AssignRoleToGroupCommandHandler;
use GardenManager\Identity\Tenancy\Application\Command\AssignRoleToMemberCommandHandler;
use GardenManager\Identity\Tests\Fixture\Authorization\AuthorizationTuples;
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
 * Requests that assign a role while another command changes what they name, each in a process of its own: a transaction
 * of this test, or a lock of a table, holds them until it commits.
 */
#[CoversClass(AssignRoleToMemberCommandHandler::class)]
#[CoversClass(AssignRoleToGroupCommandHandler::class)]
final class ConcurrentRoleAssignmentTest extends WebTestCase
{
    use ApiRequests;
    use ConcurrentCallers;
    use RecordsSpans;

    private string $subject;
    private Uuid $owner;
    private Ulid $tenant;
    private Ulid $role;
    private Ulid $group;

    protected function setUp(): void
    {
        $this->subject = Uuid::v4()->toRfc4122();
        $this->owner = AuthorizationTuples::principalOf(StubOidcProvider::accessToken($this->subject));
        $this->tenant = StoredTenants::create(self::getContainer(), owner: $this->owner);
        $this->role = StoredTenants::addRole(self::getContainer(), $this->tenant, 'Greeters', []);
        $this->group = StoredTenants::addGroup(self::getContainer(), $this->tenant, 'Pruners');
    }

    public function testARoleAssignedTwiceAtTheSameTimeIsAssignedOnce(): void
    {
        [$connection, $transaction] = $this->database();

        $answers = self::race(
            $connection,
            $transaction,
            static fn(Connection $connection): int|string => $connection->executeStatement('LOCK TABLE role IN EXCLUSIVE MODE'),
            $this->path('members/' . $this->owner->toRfc4122()),
            [$this->subject, $this->subject],
            ['{}'],
            method: 'PUT',
        );

        self::assertSame([204, 204], array_column($answers, 'status'), implode("\n", array_column($answers, 'output')));
        self::assertSame([$this->owner->toRfc4122()], TenancyRows::assigneesOf($this->role));
    }

    public function testWhatIsDeletedWhileARoleIsAssignedToItIsNotFound(): void
    {
        $leaving = AuthorizationTuples::principalOf(StubOidcProvider::accessToken(Uuid::v4()->toRfc4122()));
        StoredTenants::addMember(self::getContainer(), $this->tenant, $leaving);

        foreach ([
            ['membership', ['user_id' => $leaving->toRfc4122()], 'members/' . $leaving->toRfc4122(), 'membership-not-found'],
            ['tenant_group', ['id' => $this->group->toRfc4122()], 'groups/' . $this->group, 'group-not-found'],
            ['role', ['id' => $this->role->toRfc4122()], 'members/' . $this->owner->toRfc4122(), 'role-not-found'],
        ] as [$table, $row, $assignee, $type]) {
            [$blocked, $answer] = $this->whileInTheTenant(
                $this->tenant,
                static fn(Connection $connection): int|string => $connection->delete($table, $row),
                [$this->path($assignee), $this->subject],
            );
            self::assertSame([1, 404, $type], [$blocked, $answer['status'], $answer['body']['type'] ?? null], $answer['output']);
        }
        self::assertSame([], TenancyRows::assigneesOf($this->role));
    }

    public function testAnAssignmentThatWaitsForTheTenantHoldsNoLockOfTheRole(): void
    {
        $locked = null;

        [$blocked, $answer] = $this->whileInTheTenant(
            $this->tenant,
            static fn(Connection $connection): mixed => $connection->fetchOne('SELECT tenant_id FROM tenant FOR UPDATE'),
            [$this->path('groups/' . $this->group), $this->subject],
            static function (Connection $connection) use (&$locked): void {
                $locked = $connection->fetchOne('SELECT id FROM role FOR UPDATE NOWAIT');
            },
        );

        self::assertSame([1, 204], [$blocked, $answer['status']], $answer['output']);
        self::assertSame($this->role->toRfc4122(), $locked, 'A command that holds the tenant gets the role, as a change of its name does.');
    }

    private function path(string $assignee): string
    {
        return sprintf('/v1/tenants/%s/roles/%s/%s', $this->tenant, $this->role, $assignee);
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
