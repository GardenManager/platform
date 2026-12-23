<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Authorization;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\Command\ChangeRoleCommand;
use GardenManager\Identity\Tenancy\Application\Command\DeleteRoleCommand;
use GardenManager\Identity\Tenancy\Application\RoleAccess;
use GardenManager\Identity\Tenancy\Domain\Entity\Role;
use GardenManager\Identity\Tenancy\Domain\Enum\RolePermission;
use GardenManager\Identity\Tenancy\Domain\Persistence\RoleRepository;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\AccessTupleWriter;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\OpenFgaRoleAccess;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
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
use Symfony\Component\Console\Command\Command as ConsoleCommand;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * The order of the rows, the tuples and the commit when a command on command.bus takes permissions from a role or
 * deletes it, against the OpenFGA of the test run and the test database: a failure never leaves a permission that the
 * rows do not grant.
 */
#[CoversClass(OpenFgaRoleAccess::class)]
#[CoversClass(AccessTupleWriter::class)]
final class RoleAccessTest extends KernelTestCase
{
    use RecordsSpans;

    private const string UNREACHABLE = 'http://127.0.0.1:9';

    private ?string $apiUrl = null;
    private Principal $owner;
    private Ulid $tenant;
    private Ulid $role;

    protected function setUp(): void
    {
        $owner = Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), Uuid::v4()->toRfc4122());
        $this->owner = Principal::user($owner);
        $this->tenant = StoredTenants::create(self::getContainer(), owner: $owner);
        $this->role = StoredTenants::addRole(self::getContainer(), $this->tenant, 'Volunteers', [RolePermission::ManageMembers]);
        $this->reconcile();
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        $this->reachOpenFga();
        parent::tearDown();
    }

    public function testARevocationWhoseCommitFailsStaysUntilTheReconcileAndTheGrantOfTheSameCommandIsNeverWritten(): void
    {
        self::assertSame(['can_manage_members'], $this->granted());

        $failure = $this->dispatch(new ChangeRoleCommand($this->owner, $this->tenant, $this->role, 1, null, ['can_view_audit_log']), failTheCommit: true);

        self::assertInstanceOf(AbortedTransaction::class, $failure);
        self::assertSame('["can_manage_members"]', TenancyRows::rolesOf($this->tenant->toRfc4122())[0]['permissions'] ?? null);
        self::assertSame([], $this->granted());

        $this->reconcile();
        self::assertSame(['can_manage_members'], $this->granted(), 'The reconcile restored what the row still grants.');
    }

    public function testADeletionWhoseCommitFailsLeavesARoleWithoutAccessUntilTheReconcile(): void
    {
        $failure = $this->dispatch(new DeleteRoleCommand($this->owner, $this->tenant, $this->role, false), failTheCommit: true);

        self::assertInstanceOf(AbortedTransaction::class, $failure);
        self::assertCount(1, TenancyRows::rolesOf($this->tenant->toRfc4122()));
        self::assertSame([[], []], [$this->granted(), TupleReads::of(self::getContainer(), $this->object())]);

        $this->reconcile();
        self::assertSame(['can_manage_members'], $this->granted());
        self::assertCount(1, TupleReads::of(self::getContainer(), $this->object()));
    }

    public function testWithoutOpenFgaNeitherARevocationNorADeletionIsCommittedAndAGrantWaitsForTheProjector(): void
    {
        $apiUrl = $_SERVER['OPENFGA_API_URL'] ?? null;
        self::assertIsString($apiUrl);
        $this->apiUrl = $apiUrl;
        $access = $this->withoutOpenFga(...);

        self::assertInstanceOf(OpenFgaUnavailable::class, $access(static fn(OpenFgaRoleAccess $roles, Role $role, Principal $actor) => $roles->revokeNow($actor, $role, [RolePermission::ManageMembers])));
        self::assertInstanceOf(OpenFgaUnavailable::class, $access(static fn(OpenFgaRoleAccess $roles, Role $role, Principal $actor) => $roles->removeNow($actor, $role)));
        self::assertSame([], CapturedLog::messages('warning'));
        self::assertNull($access(static fn(OpenFgaRoleAccess $roles, Role $role, Principal $actor) => $roles->grantAfterCommit($actor, $role, [RolePermission::ManageMembers])));
        self::assertSame(['The access that a command granted was not fully written to OpenFGA; the projector of identity writes it from the outbox.'], CapturedLog::messages('warning'));

        $this->reachOpenFga();
        self::ensureKernelShutdown();
        self::assertCount(1, TenancyRows::rolesOf($this->tenant->toRfc4122()));
        self::assertSame(['can_manage_members'], $this->granted());
    }

    /**
     * Calls the access of the role in a transaction of its tenant, in a kernel that cannot reach OpenFGA.
     *
     * @param callable(OpenFgaRoleAccess, Role, Principal): void $work
     */
    private function withoutOpenFga(callable $work): ?Throwable
    {
        $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = self::UNREACHABLE;
        self::ensureKernelShutdown();
        self::bootKernel();

        return $this->inTenant(function () use ($work): void {
            $access = self::getContainer()->get(RoleAccess::class);
            $roles = self::getContainer()->get(RoleRepository::class);
            self::assertInstanceOf(OpenFgaRoleAccess::class, $access);
            self::assertInstanceOf(RoleRepository::class, $roles);
            $role = $roles->findForUpdate($this->tenant, $this->role);
            self::assertNotNull($role);
            $work($access, $role, $this->owner);
        });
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
     * @return list<string> the permissions that the store gives to the assignees of the role, sorted
     */
    private function granted(): array
    {
        $granted = [];
        foreach (TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant) as $tuple) {
            if (1 === preg_match('/#(can_[a-z_]+)@' . preg_quote($this->object(), '/') . '#assignee$/', $tuple, $parts)) {
                $granted[] = $parts[1];
            }
        }

        return $granted;
    }

    private function object(): string
    {
        return sprintf('role:%s/%s', $this->tenant, $this->role);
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
