<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Authorization;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\Command\AddGroupMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\DeleteGroupCommand;
use GardenManager\Identity\Tenancy\Application\Command\RemoveGroupMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\RemoveMemberCommand;
use GardenManager\Identity\Tenancy\Application\GroupAccess;
use GardenManager\Identity\Tenancy\Application\MembershipRemoval;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupMemberRepository;
use GardenManager\Identity\Tenancy\Domain\Persistence\GroupRepository;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\OpenFgaGroupAccess;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Persistence\Exception\AbortedTransaction;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command as ConsoleCommand;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * The order of the rows, the tuples and the commit when a command on command.bus takes a user out of a group, deletes
 * the group or removes the membership of the user, against the OpenFGA of the test run and the test database: a failure
 * never leaves a tuple that the rows do not grant.
 */
#[CoversClass(OpenFgaGroupAccess::class)]
#[CoversClass(MembershipRemoval::class)]
final class GroupAccessTest extends KernelTestCase
{
    use RecordsSpans;

    private const string UNREACHABLE = 'http://127.0.0.1:9';

    private ?string $apiUrl = null;
    private Principal $owner;
    private Uuid $member;
    private Ulid $tenant;
    private Ulid $group;

    protected function setUp(): void
    {
        $owner = self::principalId();
        $this->owner = Principal::user($owner);
        $this->member = self::principalId();
        $this->tenant = StoredTenants::create(self::getContainer(), owner: $owner);
        StoredTenants::addMember(self::getContainer(), $this->tenant, $this->member);
        $this->group = StoredTenants::addGroup(self::getContainer(), $this->tenant, 'Pruners', $this->member);
        $this->reconcile();
    }

    protected function tearDown(): void
    {
        $this->reachOpenFga();
        parent::tearDown();
    }

    public function testARemovalWhoseCommitFailsLeavesNoTupleOfTheMemberUntilTheReconcile(): void
    {
        $before = $this->tuples();
        self::assertCount(2, $before);

        $failure = $this->dispatch(new RemoveGroupMemberCommand($this->owner, $this->tenant, $this->group, $this->member), failTheCommit: true);

        self::assertInstanceOf(AbortedTransaction::class, $failure);
        self::assertSame([$this->member->toRfc4122()], TenancyRows::groupMembersOf((string) $this->group));
        self::assertSame([$this->ofTenant()], $this->tuples(), 'The user stays without what the group gave them.');

        $this->reconcile();
        self::assertSame($before, $this->tuples(), 'The reconcile restored what the row still grants.');
    }

    public function testADeletionWhoseCommitFailsLeavesNoTupleOfTheGroupUntilTheReconcile(): void
    {
        $before = $this->tuples();

        $failure = $this->dispatch(new DeleteGroupCommand($this->owner, $this->tenant, $this->group, true), failTheCommit: true);

        self::assertInstanceOf(AbortedTransaction::class, $failure);
        self::assertSame([1], array_column(TenancyRows::groupsOf($this->tenant), 'member_count'));
        self::assertSame([], $this->tuples());

        $this->reconcile();
        self::assertSame($before, $this->tuples());
    }

    public function testAnAdditionThatRollsBackWritesNoTuple(): void
    {
        $joining = self::principalId();
        StoredTenants::addMember(self::getContainer(), $this->tenant, $joining);
        $before = $this->tuples();

        $failure = $this->dispatch(new AddGroupMemberCommand($this->owner, $this->tenant, $this->group, $joining), failTheCommit: true);

        self::assertInstanceOf(AbortedTransaction::class, $failure);
        self::assertSame($before, $this->tuples());
    }

    public function testWithoutOpenFgaNeitherARemovalNorADeletionIsCommitted(): void
    {
        $before = $this->tuples();
        $apiUrl = $_SERVER['OPENFGA_API_URL'] ?? null;
        self::assertIsString($apiUrl);
        $this->apiUrl = $apiUrl;
        $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = self::UNREACHABLE;
        self::ensureKernelShutdown();
        self::bootKernel();

        foreach ([
            static fn(TenancyAccess $access, GroupAccess $groups, Group $group, GroupMember $member) => $access->revokeNow($member),
            fn(TenancyAccess $access, GroupAccess $groups, Group $group, GroupMember $member) => $groups->removeNow($this->owner, $group),
        ] as $revoke) {
            self::assertInstanceOf(OpenFgaUnavailable::class, $this->inTenant(function () use ($revoke): void {
                $container = self::getContainer();
                [$access, $groupAccess, $groups, $members] = [$container->get(TenancyAccess::class), $container->get(GroupAccess::class), $container->get(GroupRepository::class), $container->get(GroupMemberRepository::class)];
                self::assertInstanceOf(TenancyAccess::class, $access);
                self::assertInstanceOf(OpenFgaGroupAccess::class, $groupAccess);
                self::assertInstanceOf(GroupRepository::class, $groups);
                self::assertInstanceOf(GroupMemberRepository::class, $members);
                $group = $groups->findForUpdate($this->tenant, $this->group);
                $member = $members->ofUser($this->tenant, $this->group, $this->member);
                self::assertNotNull($group);
                self::assertNotNull($member);
                $revoke($access, $groupAccess, $group, $member);
            }));
        }

        $this->reachOpenFga();
        self::ensureKernelShutdown();
        self::assertSame($before, $this->tuples());
        self::assertSame([$this->member->toRfc4122()], TenancyRows::groupMembersOf((string) $this->group));
    }

    public function testRemovingAMembershipTakesTheUserOutOfEveryGroupOfTheTenantAndOfNoOther(): void
    {
        $waterers = StoredTenants::addGroup(self::getContainer(), $this->tenant, 'Waterers', $this->member);
        $elsewhere = StoredTenants::create(self::getContainer(), owner: $this->member);
        $theirs = StoredTenants::addGroup(self::getContainer(), $elsewhere, 'Pruners', $this->member);
        $this->reconcile();
        $kept = TupleReads::of(self::getContainer(), sprintf('group:%s/%s', $elsewhere, $theirs));

        self::assertNull($this->dispatch(new RemoveMemberCommand($this->owner, $this->tenant, $this->member)));

        self::assertSame([$this->ofTenant()], $this->tuples());
        self::assertSame([sprintf('group:%1$s/%2$s#tenant@tenant:%1$s', $this->tenant, $waterers)], TupleReads::of(self::getContainer(), sprintf('group:%s/%s', $this->tenant, $waterers)));
        self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $this->member->toRfc4122(), 'member', 'tenant:' . $this->tenant));
        self::assertSame([[], []], [TenancyRows::groupMembersOf((string) $this->group), TenancyRows::groupMembersOf((string) $waterers)]);
        self::assertSame([[0, 3], [0, 3]], array_map(static fn(array $group): array => [$group['member_count'], $group['version']], TenancyRows::groupsOf($this->tenant)));
        self::assertSame([[$this->member->toRfc4122()], $kept], [TenancyRows::groupMembersOf((string) $theirs), TupleReads::of(self::getContainer(), sprintf('group:%s/%s', $elsewhere, $theirs))]);
        $events = TenancyRows::eventsOf(Uuid::fromString(substr((string) $this->owner, strlen('user:'))));
        self::assertSame(['identity.group.member-removed.v1' => 2, 'audit.permission.changed.v1' => 3, 'identity.membership.revoked.v1' => 1, 'audit.data.changed.v1' => 1], array_count_values(array_column($events, 'type')), 'Each group and the tenant are revoked.');
    }

    private function ofTenant(): string
    {
        return sprintf('group:%1$s/%2$s#tenant@tenant:%1$s', $this->tenant, $this->group);
    }

    private static function principalId(): Uuid
    {
        return Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), Uuid::v4()->toRfc4122());
    }

    /**
     * Dispatches the command inside the tenant and, when asked, aborts the transaction after it, so that its commit
     * fails.
     */
    private function dispatch(Command $command, bool $failTheCommit = false): ?Throwable
    {
        return $this->inTenant(static function () use ($command, $failTheCommit): void {
            $commands = self::getContainer()->get(CommandBus::class);
            $connection = self::getContainer()->get('doctrine.dbal.default_connection');
            self::assertInstanceOf(CommandBus::class, $commands);
            self::assertInstanceOf(Connection::class, $connection);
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
     * @phpstan-impure
     *
     * @return list<string> the tuples of the group, sorted
     */
    private function tuples(): array
    {
        return TupleReads::of(self::getContainer(), sprintf('group:%s/%s', $this->tenant, $this->group));
    }

    private function reconcile(): void
    {
        self::ensureKernelShutdown();
        $reconcile = new CommandTester(new Application(self::bootKernel())->find('identity:authz:reconcile'));
        $reconcile->execute([]);
        self::assertSame(ConsoleCommand::SUCCESS, $reconcile->getStatusCode(), $reconcile->getDisplay());
    }

    private function reachOpenFga(): void
    {
        if (null !== $this->apiUrl) {
            $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = $this->apiUrl;
        }
    }
}
