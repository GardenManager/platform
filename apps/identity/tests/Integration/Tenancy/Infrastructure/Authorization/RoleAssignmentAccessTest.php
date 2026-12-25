<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Authorization;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Identity\Tenancy\Application\Command\AddGroupMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\AssignRoleToGroupCommand;
use GardenManager\Identity\Tenancy\Application\Command\AssignRoleToMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\ChangeRoleCommand;
use GardenManager\Identity\Tenancy\Application\Command\CreateGroupCommand;
use GardenManager\Identity\Tenancy\Application\Command\CreateRoleCommand;
use GardenManager\Identity\Tenancy\Application\Command\DeleteGroupCommand;
use GardenManager\Identity\Tenancy\Application\Command\RemoveMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\UnassignRoleFromGroupCommand;
use GardenManager\Identity\Tenancy\Application\Command\UnassignRoleFromMemberCommand;
use GardenManager\Identity\Tenancy\Application\MembershipRemoval;
use GardenManager\Identity\Tenancy\Application\RoleAccess;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Enum\DefaultRole;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleAssignmentRepository;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\AccessTupleWriter;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\OpenFgaGroupAccess;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\OpenFgaRoleAccess;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\OpenFgaTenancyAccess;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Authz\Testing\RecordingHttpClient;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Persistence\Exception\AbortedTransaction;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * The order of the rows, the tuples and the commit when a command on command.bus assigns a role, takes it back or
 * removes its assignee, against the OpenFGA of the test run and the test database: a failure never leaves a tuple that
 * the rows do not grant, and a grant that another command revoked before it was written is not written.
 */
#[CoversClass(OpenFgaRoleAccess::class)]
#[CoversClass(OpenFgaGroupAccess::class)]
#[CoversClass(OpenFgaTenancyAccess::class)]
#[CoversClass(AccessTupleWriter::class)]
#[CoversClass(MembershipRemoval::class)]
final class RoleAssignmentAccessTest extends KernelTestCase
{
    use RecordsSpans;

    private const string UNREACHABLE = 'http://127.0.0.1:9';

    private ?string $apiUrl = null;
    private Principal $owner;
    private Uuid $member;
    private Ulid $tenant;
    private Ulid $role;
    private Ulid $group;

    protected function setUp(): void
    {
        CapturedLog::clear();
        $owner = self::principalId();
        $this->owner = Principal::user($owner);
        $this->member = self::principalId();
        $this->tenant = StoredTenants::create(self::getContainer(), owner: $owner);
        StoredTenants::addMember(self::getContainer(), $this->tenant, $this->member);
        $this->role = StoredTenants::addRole(self::getContainer(), $this->tenant, 'Greeters', [RolePermission::ManageMembers]);
        $this->group = StoredTenants::addGroup(self::getContainer(), $this->tenant, 'Pruners', $this->member);
    }

    protected function tearDown(): void
    {
        $this->reachOpenFga();
        parent::tearDown();
    }

    public function testTakingARoleBackRemovesTheTupleEvenWhenTheCommitThenFails(): void
    {
        StoredTenants::assignRole(self::getContainer(), $this->tenant, $this->role, $this->member);
        StoredTenants::assignRole(self::getContainer(), $this->tenant, $this->role, $this->group);
        $this->reconcile();
        $before = $this->tuples();
        self::assertSame([$this->ofGroup(), $this->ofMember(), $this->ofTenant()], $before);

        foreach ([new UnassignRoleFromMemberCommand($this->owner, $this->tenant, $this->role, $this->member), new UnassignRoleFromGroupCommand($this->owner, $this->tenant, $this->role, $this->group)] as $command) {
            self::assertInstanceOf(AbortedTransaction::class, $this->dispatch($command, failTheCommit: true));
        }

        self::assertSame([$this->member->toRfc4122(), (string) $this->group], TenancyRows::assigneesOf($this->role), 'The rows stay.');
        self::assertSame([$this->ofTenant()], $this->tuples(), 'The access is gone all the same.');
        self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $this->member->toRfc4122(), 'can_manage_members', 'tenant:' . $this->tenant));

        $this->reconcile();
        self::assertSame($before, $this->tuples(), 'The reconcile restored what the rows still grant.');
    }

    public function testADeletedGroupWhoseCommitFailsLeavesItsRoleWithoutIt(): void
    {
        StoredTenants::assignRole(self::getContainer(), $this->tenant, $this->role, $this->group);
        $this->reconcile();

        self::assertInstanceOf(AbortedTransaction::class, $this->dispatch(new DeleteGroupCommand($this->owner, $this->tenant, $this->group, true), failTheCommit: true));

        self::assertSame([(string) $this->group], TenancyRows::assigneesOf($this->role));
        self::assertSame([$this->ofTenant()], $this->tuples());
    }

    public function testAnAssignmentThatRollsBackWritesNoTuple(): void
    {
        $this->reconcile();

        self::assertInstanceOf(AbortedTransaction::class, $this->dispatch(new AssignRoleToMemberCommand($this->owner, $this->tenant, $this->role, $this->member), failTheCommit: true));

        self::assertSame([[], [$this->ofTenant()]], [TenancyRows::assigneesOf($this->role), $this->tuples()]);
    }

    public function testWithoutOpenFgaARoleIsNotTakenBackAndAnAssignmentIsKeptForTheProjector(): void
    {
        StoredTenants::assignRole(self::getContainer(), $this->tenant, $this->role, $this->member);
        $this->reconcile();
        $before = $this->tuples();
        $this->unreachOpenFga();

        self::assertInstanceOf(OpenFgaUnavailable::class, $this->inTenant(function (): void {
            $container = self::getContainer();
            [$access, $assignments] = [$container->get(RoleAccess::class), $container->get(RoleAssignmentRepository::class)];
            self::assertInstanceOf(RoleAccess::class, $access);
            self::assertInstanceOf(RoleAssignmentRepository::class, $assignments);
            $assignment = $assignments->toMemberForUpdate($this->tenant, $this->role, $this->member);
            self::assertNotNull($assignment);
            $assignments->remove($assignment);
            $access->unassignNow($this->owner, $assignment);
        }));
        self::assertNull($this->inTenant(function (): void {
            $container = self::getContainer();
            [$access, $assignments] = [$container->get(RoleAccess::class), $container->get(RoleAssignmentRepository::class)];
            self::assertInstanceOf(RoleAccess::class, $access);
            self::assertInstanceOf(RoleAssignmentRepository::class, $assignments);
            $assignment = $assignments->toMemberForUpdate($this->tenant, $this->role, $this->member);
            self::assertNotNull($assignment);
            $access->assignAfterCommit($this->owner, $assignment);
        }));

        self::assertContains('The access that a command granted was not fully written to OpenFGA; the projector of identity writes it from the outbox.', CapturedLog::messages());
        $this->reachOpenFga();
        self::ensureKernelShutdown();
        self::assertSame([[$this->member->toRfc4122()], $before], [TenancyRows::assigneesOf($this->role), $this->tuples()]);
    }

    public function testRemovingAMembershipTakesTheRolesOfTheUserBackAndLeavesThoseOfTheGroup(): void
    {
        StoredTenants::assignRole(self::getContainer(), $this->tenant, $this->role, $this->member);
        StoredTenants::assignRole(self::getContainer(), $this->tenant, $this->role, $this->group);
        $auditor = StoredTenants::addDefaultRole(self::getContainer(), $this->tenant, DefaultRole::Auditor);
        StoredTenants::assignRole(self::getContainer(), $this->tenant, $auditor, $this->member);
        $this->reconcile();

        self::assertNull($this->dispatch(new RemoveMemberCommand($this->owner, $this->tenant, $this->member)));

        self::assertSame([[(string) $this->group], []], [TenancyRows::assigneesOf($this->role), TenancyRows::assigneesOf($auditor)]);
        self::assertSame([$this->ofGroup(), $this->ofTenant()], $this->tuples());
        self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $this->member->toRfc4122(), 'can_manage_members', 'tenant:' . $this->tenant));
        $events = TenancyRows::eventsOf(Uuid::fromString(substr((string) $this->owner, strlen('user:'))));
        self::assertSame(['identity.role-assignment.deleted.v1' => 2, 'audit.permission.changed.v1' => 4, 'identity.group.member-removed.v1' => 1, 'identity.membership.revoked.v1' => 1, 'audit.data.changed.v1' => 1], array_count_values(array_column($events, 'type')));
    }

    public function testAnAssignmentThatWasTakenBackBeforeItsTupleWasWrittenIsNotWritten(): void
    {
        $this->reconcile();

        foreach ([new AssignRoleToMemberCommand($this->owner, $this->tenant, $this->role, $this->member), new AssignRoleToGroupCommand($this->owner, $this->tenant, $this->role, $this->group)] as $command) {
            self::assertNull($this->dispatch($command, overtakenBy: fn() => $this->withoutTheTenant('role_assignment', ['role_id' => $this->role->toRfc4122()])));
            self::assertSame([[], [$this->ofTenant()]], [TenancyRows::assigneesOf($this->role), $this->tuples()]);
        }
        self::assertSame([], array_filter(CapturedLog::messages(), static fn(string $message): bool => str_contains($message, 'callback')));
    }

    public function testAGroupMemberWhoLeftBeforeTheTupleWasWrittenIsNotWritten(): void
    {
        $waterers = StoredTenants::addGroup(self::getContainer(), $this->tenant, 'Waterers');
        $this->reconcile();

        self::assertNull($this->dispatch(new AddGroupMemberCommand($this->owner, $this->tenant, $waterers, $this->member), overtakenBy: fn() => $this->withoutTheTenant('group_member', ['group_id' => $waterers->toRfc4122()])));

        self::assertSame([sprintf('group:%1$s/%2$s#tenant@tenant:%1$s', $this->tenant, $waterers)], TupleReads::of(self::getContainer(), sprintf('group:%s/%s', $this->tenant, $waterers)));
    }

    public function testAPermissionThatTheRoleLostBeforeItsTupleWasWrittenIsNotWritten(): void
    {
        StoredTenants::assignRole(self::getContainer(), $this->tenant, $this->role, $this->member);
        $this->reconcile();
        $holds = fn(string $permission): bool => TupleReads::holds(self::getContainer(), 'user:' . $this->member->toRfc4122(), $permission, 'tenant:' . $this->tenant);

        self::assertNull($this->dispatch(
            new ChangeRoleCommand($this->owner, $this->tenant, $this->role, 1, null, ['can_manage_members', 'can_manage_roles', 'can_view_audit_log']),
            overtakenBy: fn(): int|string => $this->system()->update('role', ['permissions' => '["can_manage_members","can_view_audit_log"]'], ['id' => $this->role->toRfc4122()]),
        ));

        self::assertSame([true, false, true], array_map($holds, ['can_manage_members', 'can_manage_roles', 'can_view_audit_log']));
    }

    /**
     * Every row whose access a command grants inside a tenant: while the tuples are on their way to OpenFGA, no other
     * command can remove or change it, or suspend its tenant.
     */
    public function testARevocationWaitsUntilTheTuplesOfTheGrantAreWritten(): void
    {
        $waterers = StoredTenants::addGroup(self::getContainer(), $this->tenant, 'Waterers');
        $ofRole = ['id' => $this->role->toRfc4122()];
        $created = Role::newId();
        $founded = Group::newId();
        $membership = function (): void {
            [$memberships, $access] = [self::getContainer()->get(MembershipRepository::class), self::getContainer()->get(TenancyAccess::class)];
            self::assertInstanceOf(MembershipRepository::class, $memberships);
            self::assertInstanceOf(TenancyAccess::class, $access);
            $member = $memberships->ofUser($this->tenant, $this->member);
            self::assertNotNull($member);
            $access->grantAfterCommit($member);
        };

        foreach ([
            'an assignment to a member' => [new AssignRoleToMemberCommand($this->owner, $this->tenant, $this->role, $this->member), 'role_assignment', ['role_id' => $this->role->toRfc4122()]],
            'an assignment to a group' => [new AssignRoleToGroupCommand($this->owner, $this->tenant, $this->role, $this->group), 'role_assignment', ['group_id' => $this->group->toRfc4122()]],
            'a member of a group' => [new AddGroupMemberCommand($this->owner, $this->tenant, $waterers, $this->member), 'group_member', ['group_id' => $waterers->toRfc4122()]],
            'a permission of a role' => [new ChangeRoleCommand($this->owner, $this->tenant, $this->role, 1, null, ['can_manage_members', 'can_view_audit_log']), 'role', $ofRole],
            'a new role' => [new CreateRoleCommand($this->owner, $this->tenant, $created, 'Readers', ['can_view_audit_log']), 'role', ['id' => $created->toRfc4122()]],
            'a new group' => [new CreateGroupCommand($this->owner, $this->tenant, $founded, 'Diggers', ''), 'tenant_group', ['id' => $founded->toRfc4122()]],
            'a membership' => [$membership, 'membership', ['user_id' => $this->member->toRfc4122(), 'tenant_id' => $this->tenant->toRfc4122()]],
        ] as $grant => [$work, $table, $row]) {
            self::assertSame(['55P03', '55P03'], $this->revocationsWhileWriting($work, [$table => $row, 'tenant' => ['tenant_id' => $this->tenant->toRfc4122()]]), $grant);
        }
    }

    /**
     * Grants, and at each write of tuples to OpenFGA tries to lock each of the rows for a change on another connection.
     *
     * @param Command|(callable(): void) $grant
     * @param array<string, array<string, string>> $rows by their table
     *
     * @return list<string|null> the SQLSTATE of each try, null for one that got the lock
     */
    private function revocationsWhileWriting(Command|callable $grant, array $rows): array
    {
        $client = self::getContainer()->get(RecordingHttpClient::class);
        self::assertInstanceOf(RecordingHttpClient::class, $client);
        $system = $this->system();
        $system->executeStatement("SET lock_timeout = '200ms'");
        $tries = [];
        $client->before = static function (string $url, mixed $json) use ($system, $rows, &$tries): void {
            if (!str_ends_with($url, '/write') || !is_array($json) || !isset($json['writes'])) {
                return;
            }
            foreach ($rows as $table => $row) {
                try {
                    $locked = $system->createQueryBuilder()->select('1')->from($table)->forUpdate();
                    foreach ($row as $column => $value) {
                        $locked->andWhere(sprintf('%s = %s', $column, $locked->createNamedParameter($value)));
                    }
                    self::assertNotSame([], $locked->fetchFirstColumn(), 'The row to lock is there.');
                    $tries[] = null;
                } catch (DriverException $refused) {
                    $tries[] = $refused->getSQLState();
                }
            }
        };
        try {
            self::assertNull($grant instanceof Command ? $this->dispatch($grant) : $this->inTenant($grant));
        } finally {
            $client->before = null;
            $system->close();
        }

        return $tries;
    }

    private function ofTenant(): string
    {
        return sprintf('role:%1$s/%2$s#tenant@tenant:%1$s', $this->tenant, $this->role);
    }

    private function ofMember(): string
    {
        return sprintf('role:%s/%s#assignee@user:%s', $this->tenant, $this->role, $this->member->toRfc4122());
    }

    private function ofGroup(): string
    {
        return sprintf('role:%1$s/%2$s#assignee@group:%1$s/%3$s#member', $this->tenant, $this->role, $this->group);
    }

    private static function principalId(): Uuid
    {
        return Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), Uuid::v4()->toRfc4122());
    }

    /**
     * Dispatches the command inside the tenant. When asked, it aborts the transaction after the command, so that its
     * commit fails, or runs $overtakenBy between the commit and the write of the tuples.
     *
     * @param (callable(): mixed)|null $overtakenBy
     */
    private function dispatch(Command $command, bool $failTheCommit = false, ?callable $overtakenBy = null): ?Throwable
    {
        return $this->inTenant(static function () use ($command, $failTheCommit, $overtakenBy): void {
            $commands = self::getContainer()->get(CommandBus::class);
            $connection = self::getContainer()->get('doctrine.dbal.default_connection');
            $transaction = self::getContainer()->get(TenantTransaction::class);
            self::assertInstanceOf(CommandBus::class, $commands);
            self::assertInstanceOf(Connection::class, $connection);
            self::assertInstanceOf(TenantTransaction::class, $transaction);
            if (null !== $overtakenBy) {
                $transaction->afterCommit(static function () use ($overtakenBy): void {
                    $overtakenBy();
                });
            }
            $commands->dispatch($command);
            if ($failTheCommit) {
                try {
                    $connection->executeStatement('SELECT 1 / 0');
                } catch (Throwable) {
                }
            }
        });
    }

    /**
     * @param callable(): void $work
     */
    private function inTenant(callable $work): ?Throwable
    {
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        $context->reset();
        $context->enter($this->tenant);
        try {
            $transaction->run($work);
        } catch (Throwable $failure) {
            return $failure;
        } finally {
            $context->reset();
        }

        return null;
    }

    /**
     * Deletes rows as another command would, on a connection of its own.
     *
     * @param array<string, string> $criteria
     */
    private function withoutTheTenant(string $table, array $criteria): void
    {
        self::assertSame(1, $this->system()->delete($table, $criteria));
    }

    private function system(): Connection
    {
        $url = $_SERVER['DATABASE_URL'] ?? null;
        self::assertIsString($url);

        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse(str_replace('//identity_app:', '//identity_system:', $url)));
    }

    /**
     * @phpstan-impure
     *
     * @return list<string> the tuples of the role itself, sorted
     */
    private function tuples(): array
    {
        return TupleReads::of(self::getContainer(), sprintf('role:%s/%s', $this->tenant, $this->role));
    }

    private function reconcile(): void
    {
        self::ensureKernelShutdown();
        $reconcile = new CommandTester(new Application(self::bootKernel())->find('identity:authz:reconcile'));
        $reconcile->execute([]);
        self::assertSame(0, $reconcile->getStatusCode(), $reconcile->getDisplay());
    }

    private function unreachOpenFga(): void
    {
        $apiUrl = $_SERVER['OPENFGA_API_URL'] ?? null;
        self::assertIsString($apiUrl);
        $this->apiUrl = $apiUrl;
        $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = self::UNREACHABLE;
        self::ensureKernelShutdown();
        self::bootKernel();
    }

    private function reachOpenFga(): void
    {
        if (null !== $this->apiUrl) {
            $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = $this->apiUrl;
        }
    }
}
