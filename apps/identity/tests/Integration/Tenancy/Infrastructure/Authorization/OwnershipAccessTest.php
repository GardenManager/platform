<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Authorization;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Identity\Tenancy\Application\Command\DemoteOwnerCommand;
use GardenManager\Identity\Tenancy\Application\Command\PromoteMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\RemoveMemberCommand;
use GardenManager\Identity\Tenancy\Application\Command\SyncTenantAccessCommand;
use GardenManager\Identity\Tenancy\Application\Command\TransferOwnershipCommand;
use GardenManager\Identity\Tenancy\Application\OwnershipChange;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\AccessTupleWriter;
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
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * The tuples of a membership whose role changes, by commands on command.bus, against the OpenFGA of the test run and the
 * test database: no failure leaves an access that the rows do not grant, and no step takes the tenant from its member.
 */
#[CoversClass(OpenFgaTenancyAccess::class)]
#[CoversClass(AccessTupleWriter::class)]
#[CoversClass(OwnershipChange::class)]
final class OwnershipAccessTest extends KernelTestCase
{
    use RecordsSpans;

    private Uuid $owner;
    private Uuid $user;
    private Ulid $tenant;

    protected function setUp(): void
    {
        CapturedLog::clear();
        $this->owner = self::principalId();
        $this->user = self::principalId();
        $this->tenant = StoredTenants::create(self::getContainer(), owner: $this->owner);
    }

    public function testADemotionWritesTheRowThenTheMemberThenDeletesTheOwnerBeforeTheCommit(): void
    {
        StoredTenants::addOwner(self::getContainer(), $this->tenant, $this->user);
        $steps = [];

        self::assertNull($this->dispatch($this->demotion(), beforeWrite: function (array $json) use (&$steps): void {
            $connection = self::getContainer()->get('doctrine.dbal.default_connection');
            self::assertInstanceOf(Connection::class, $connection);
            $steps[] = [
                $connection->createQueryBuilder()->select('role')->from('membership')->where('user_id = :user')->setParameter('user', $this->user->toRfc4122())->fetchOne(),
                array_keys(array_intersect_key($json, ['writes' => true, 'deletes' => true])),
                array_column(TenancyRows::membershipsOf($this->tenant->toRfc4122()), 'role', 'user_id')[$this->user->toRfc4122()] ?? null,
                $this->holds('can_view_tenant'),
            ];
        }));

        self::assertSame([['member', ['writes'], 'owner', true], ['member', ['deletes'], 'owner', true]], $steps);
        self::assertSame([[$this->tuple('member')], 'member'], [$this->tuples(), $this->role()]);
        self::assertSame([true, false], [$this->holds('can_view_tenant'), $this->holds('can_manage_tenant')]);
    }

    public function testADemotionWhoseCommitFailedLeavesLessThanTheRowsGrantUntilTheReconcile(): void
    {
        StoredTenants::addOwner(self::getContainer(), $this->tenant, $this->user);

        self::assertInstanceOf(AbortedTransaction::class, $this->dispatch($this->demotion(), failTheCommit: true));

        self::assertSame(['owner', [$this->tuple('member')]], [$this->role(), $this->tuples()]);
        self::assertSame([true, false], [$this->holds('can_view_tenant'), $this->holds('can_manage_tenant')]);

        $this->reconcile();
        self::assertSame([$this->tuple('owner')], $this->tuples());
    }

    public function testAnOwnerWhoIsRemovedAfterAFailedDemotionKeepsNoAccess(): void
    {
        StoredTenants::addOwner(self::getContainer(), $this->tenant, $this->user);
        self::assertInstanceOf(AbortedTransaction::class, $this->dispatch($this->demotion(), failTheCommit: true));

        self::assertNull($this->dispatch(new RemoveMemberCommand(Principal::user($this->owner), $this->tenant, $this->user)));

        self::assertSame([null, []], [$this->role(), $this->tuples()]);
        self::assertFalse($this->holds('can_view_tenant'));
    }

    public function testADemotionThatOpenFgaDoesNotAnswerFailsAndKeepsTheOwner(): void
    {
        StoredTenants::addOwner(self::getContainer(), $this->tenant, $this->user);

        self::assertInstanceOf(OpenFgaUnavailable::class, $this->dispatch($this->demotion(), beforeWrite: static fn(): never => throw new TransportException('No answer.')));

        self::assertSame(['owner', [$this->tuple('owner')]], [$this->role(), $this->tuples()]);
    }

    public function testAPromotionGrantsAfterTheCommitAndLeavesNoTupleOfTheMember(): void
    {
        StoredTenants::addMember(self::getContainer(), $this->tenant, $this->user);
        $steps = [];

        self::assertNull($this->dispatch($this->promotion(), beforeWrite: function (array $json) use (&$steps): void {
            $steps[] = [array_keys(array_intersect_key($json, ['writes' => true, 'deletes' => true])), $this->role(), $this->holds('can_view_tenant')];
        }));

        self::assertSame([[['writes'], 'owner', true], [['deletes'], 'owner', true]], $steps);
        self::assertSame([$this->tuple('owner')], $this->tuples());
        self::assertTrue($this->holds('can_manage_tenant'));
    }

    public function testAPromotionThatRollsBackWritesNoTuple(): void
    {
        StoredTenants::addMember(self::getContainer(), $this->tenant, $this->user);

        self::assertInstanceOf(AbortedTransaction::class, $this->dispatch($this->promotion(), failTheCommit: true));

        self::assertSame(['member', [$this->tuple('member')]], [$this->role(), $this->tuples()]);
    }

    public function testAPromotionWhoseWriteFailedIsLoggedAndARemovalThenLeavesNoAccess(): void
    {
        StoredTenants::addMember(self::getContainer(), $this->tenant, $this->user);

        self::assertNull($this->dispatch($this->promotion(), beforeWrite: static fn(): never => throw new TransportException('No answer.')));

        self::assertSame(['owner', [$this->tuple('member')]], [$this->role(), $this->tuples()]);
        self::assertSame(['The access that a command granted was not fully written to OpenFGA; the projector of identity writes it from the outbox.'], CapturedLog::messages('warning'));

        self::assertNull($this->dispatch(new RemoveMemberCommand(Principal::user($this->owner), $this->tenant, $this->user)));
        self::assertSame([null, []], [$this->role(), $this->tuples()]);
    }

    public function testADemotionWhoseSecondWriteFailedKeepsTheOwnerAndARemovalThenLeavesNoAccess(): void
    {
        StoredTenants::addOwner(self::getContainer(), $this->tenant, $this->user);

        self::assertInstanceOf(OpenFgaUnavailable::class, $this->dispatch($this->demotion(), beforeWrite: self::noDeletion()));

        self::assertSame(['owner', [$this->tuple('member'), $this->tuple('owner')]], [$this->role(), $this->tuples()]);
        self::assertNull($this->dispatch(new RemoveMemberCommand(Principal::user($this->owner), $this->tenant, $this->user)));
        self::assertSame([null, []], [$this->role(), $this->tuples()]);
    }

    public function testAPromotionWhoseSecondWriteFailedMakesTheOwnerAndTheReconcileDeletesTheRest(): void
    {
        StoredTenants::addMember(self::getContainer(), $this->tenant, $this->user);

        self::assertNull($this->dispatch($this->promotion(), beforeWrite: self::noDeletion()));

        self::assertSame(['owner', [$this->tuple('member'), $this->tuple('owner')]], [$this->role(), $this->tuples()]);
        self::assertCount(1, CapturedLog::messages('warning'));
        $this->reconcile();
        self::assertSame([$this->tuple('owner')], $this->tuples());
    }

    public function testATransferWhoseGrantFailedTakesTheOwnershipAndLeavesTheNewOwnerAMemberUntilTheSyncWhichKeepsTheirTenant(): void
    {
        StoredTenants::addMember(self::getContainer(), $this->tenant, $this->user);
        $user = 'user:' . $this->user->toRfc4122();
        $noGrant = static fn(array $json): mixed => str_contains(json_encode($json['writes'] ?? null, JSON_THROW_ON_ERROR), $user) ? throw new TransportException('No answer.') : null;

        self::assertNull($this->dispatch(new TransferOwnershipCommand(Principal::user($this->owner), $this->tenant, $this->owner, $this->user), beforeWrite: $noGrant));

        self::assertSame(['owner', [$this->tuple('member')]], [$this->role(), $this->tuples()]);
        self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $this->owner->toRfc4122(), 'can_manage_tenant', 'tenant:' . $this->tenant));

        $kept = [];
        self::assertNull($this->dispatch(new SyncTenantAccessCommand(Principal::service('identity'), $this->tenant), beforeWrite: function () use (&$kept): void {
            $kept[] = $this->holds('can_view_tenant');
        }));
        self::assertSame([[true, true], [$this->tuple('owner')]], [$kept, $this->tuples()]);
    }

    public function testAPromotionThatADemotionOvertookGrantsNothing(): void
    {
        StoredTenants::addMember(self::getContainer(), $this->tenant, $this->user);

        self::assertNull($this->dispatch($this->promotion(), overtakenBy: fn() => self::assertSame(1, $this->system()->update('membership', ['role' => 'member'], ['tenant_id' => $this->tenant->toRfc4122(), 'user_id' => $this->user->toRfc4122()]))));

        self::assertSame(['member', [$this->tuple('member')]], [$this->role(), $this->tuples()]);
    }

    public function testATransferWhoseCommitFailedMakesNobodyAnOwnerWhoWasNone(): void
    {
        StoredTenants::addMember(self::getContainer(), $this->tenant, $this->user);

        self::assertInstanceOf(AbortedTransaction::class, $this->dispatch(new TransferOwnershipCommand(Principal::user($this->owner), $this->tenant, $this->owner, $this->user), failTheCommit: true));

        self::assertSame(['member', [$this->tuple('member')]], [$this->role(), $this->tuples()]);
        self::assertFalse($this->holds('can_manage_tenant'));
        $this->reconcile();
        self::assertTrue(TupleReads::holds(self::getContainer(), 'user:' . $this->owner->toRfc4122(), 'can_manage_tenant', 'tenant:' . $this->tenant));
    }

    /**
     * @return callable(array<array-key, mixed>): mixed
     */
    private static function noDeletion(): callable
    {
        return static fn(array $json): mixed => isset($json['deletes']) ? throw new TransportException('No answer.') : null;
    }

    private function demotion(): DemoteOwnerCommand
    {
        return new DemoteOwnerCommand(Principal::user($this->owner), $this->tenant, $this->user);
    }

    private function promotion(): PromoteMemberCommand
    {
        return new PromoteMemberCommand(Principal::user($this->owner), $this->tenant, $this->user);
    }

    private function tuple(string $relation): string
    {
        return sprintf('tenant:%s#%s@user:%s', $this->tenant, $relation, $this->user->toRfc4122());
    }

    /**
     * @phpstan-impure
     *
     * @return list<string> the tuples of the user in the tenant, sorted
     */
    private function tuples(): array
    {
        return array_values(array_filter(TupleReads::of(self::getContainer(), 'tenant:' . $this->tenant), fn(string $tuple): bool => str_ends_with($tuple, '@user:' . $this->user->toRfc4122())));
    }

    /**
     * @phpstan-impure
     */
    private function role(): ?string
    {
        return array_column(TenancyRows::membershipsOf($this->tenant->toRfc4122()), 'role', 'user_id')[$this->user->toRfc4122()] ?? null;
    }

    /**
     * @phpstan-impure
     */
    private function holds(string $relation): bool
    {
        return TupleReads::holds(self::getContainer(), 'user:' . $this->user->toRfc4122(), $relation, 'tenant:' . $this->tenant);
    }

    private static function principalId(): Uuid
    {
        return Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), Uuid::v4()->toRfc4122());
    }

    /**
     * Dispatches the command inside the tenant. When asked, it calls $beforeWrite before each write of tuples, aborts the
     * transaction after the command, so that its commit fails, or runs $overtakenBy between the commit and the write.
     *
     * @param (callable(array<array-key, mixed>): mixed)|null $beforeWrite
     * @param (callable(): mixed)|null                        $overtakenBy
     */
    private function dispatch(Command $command, ?callable $beforeWrite = null, bool $failTheCommit = false, ?callable $overtakenBy = null): ?Throwable
    {
        $client = self::getContainer()->get(RecordingHttpClient::class);
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        $commands = self::getContainer()->get(CommandBus::class);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(RecordingHttpClient::class, $client);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(CommandBus::class, $commands);
        self::assertInstanceOf(Connection::class, $connection);
        $client->before = null === $beforeWrite ? null : static function (string $url, mixed $json) use ($beforeWrite): void {
            if (str_ends_with($url, '/write') && is_array($json)) {
                $beforeWrite($json);
            }
        };
        $context->reset();
        $context->enter($this->tenant);
        try {
            $transaction->run(static function () use ($transaction, $commands, $connection, $command, $failTheCommit, $overtakenBy): void {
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
        } catch (Throwable $failure) {
            return $failure;
        } finally {
            $client->before = null;
            $context->reset();
        }

        return null;
    }

    private function system(): Connection
    {
        $url = $_SERVER['DATABASE_URL'] ?? null;
        self::assertIsString($url);

        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse(str_replace('//identity_app:', '//identity_system:', $url)));
    }

    private function reconcile(): void
    {
        self::ensureKernelShutdown();
        $reconcile = new CommandTester(new Application(self::bootKernel())->find('identity:authz:reconcile'));
        $reconcile->execute([]);
        self::assertSame(0, $reconcile->getStatusCode(), $reconcile->getDisplay());
    }
}
