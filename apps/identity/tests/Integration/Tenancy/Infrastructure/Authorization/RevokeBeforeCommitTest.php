<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Authorization;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\Command\RemoveMemberCommand;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\OpenFgaTenancyAccess;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Api\Http\ProblemDetailsListener;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Authz\Testing\RecordingHttpClient;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Persistence\Exception\AbortedTransaction;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * The revocation of the access of a membership by a command on command.bus, against the OpenFGA of the test run and
 * the test database: the row goes first, then the tuple, then the commit, and a failure never leaves the access.
 */
#[CoversClass(OpenFgaTenancyAccess::class)]
final class RevokeBeforeCommitTest extends KernelTestCase
{
    use RecordsSpans;

    /** Another owner of the tenant, so that the owner may leave it. */
    private Uuid $coOwner;

    protected function setUp(): void
    {
        $this->coOwner = self::principalId();
    }

    public function testTheRowIsGoneInTheTransactionBeforeTheTupleAndBothAreGoneAfterTheCommit(): void
    {
        $owner = self::principalId();
        $tenant = StoredTenants::create(self::getContainer(), owner: $owner);
        StoredTenants::addOwner(self::getContainer(), $tenant, $this->coOwner);

        $client = self::getContainer()->get(RecordingHttpClient::class);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(RecordingHttpClient::class, $client);
        self::assertInstanceOf(Connection::class, $connection);
        $rows = [];
        $client->before = static function (string $url, mixed $json) use ($connection, $owner, &$rows): void {
            if (str_ends_with($url, '/write') && is_array($json) && isset($json['deletes'])) {
                $rows[] = $connection->createQueryBuilder()->select('count(*)')->from('membership')->where('user_id = :user')->setParameter('user', $owner->toRfc4122())->fetchOne();
            }
        };

        self::assertNull($this->removeOwner($tenant, $owner));

        $client->before = null;
        self::assertSame([0], $rows, 'The revocation wrote the removal of the row before it deleted the tuple.');
        self::assertSame([['user_id' => $this->coOwner->toRfc4122(), 'role' => 'owner']], TenancyRows::membershipsOf($tenant->toRfc4122()));
        self::assertFalse(TupleReads::holds(self::getContainer(), 'user:' . $owner->toRfc4122(), 'owner', 'tenant:' . $tenant));
    }

    public function testARevocationWhoseCommitFailedKeepsTheAccessRemovedUntilTheReconcileWritesItAgain(): void
    {
        $owner = self::principalId();
        $tenant = StoredTenants::create(self::getContainer(), owner: $owner);
        StoredTenants::addOwner(self::getContainer(), $tenant, $this->coOwner);
        $user = 'user:' . $owner->toRfc4122();
        self::assertTrue(TupleReads::holds(self::getContainer(), $user, 'owner', 'tenant:' . $tenant));

        $failure = $this->removeOwner($tenant, $owner, failTheCommit: true);

        self::assertInstanceOf(AbortedTransaction::class, $failure);
        self::assertEqualsCanonicalizing([['user_id' => $owner->toRfc4122(), 'role' => 'owner'], ['user_id' => $this->coOwner->toRfc4122(), 'role' => 'owner']], TenancyRows::membershipsOf($tenant->toRfc4122()));
        self::assertFalse(TupleReads::holds(self::getContainer(), $user, 'owner', 'tenant:' . $tenant), 'The access stays removed.');
        self::assertFalse(TupleReads::holds(self::getContainer(), $user, 'can_view_tenant', 'tenant:' . $tenant), 'The gate refuses the user.');

        self::ensureKernelShutdown();
        $reconcile = new CommandTester(new Application(self::bootKernel())->find('identity:authz:reconcile'));
        $reconcile->execute([]);

        self::assertSame(Command::SUCCESS, $reconcile->getStatusCode(), $reconcile->getDisplay());
        self::assertTrue(TupleReads::holds(self::getContainer(), $user, 'owner', 'tenant:' . $tenant), 'The reconcile restored what the row still grants.');
    }

    public function testARevocationThatOpenFgaDoesNotAnswerFailsTheCommandWithA503ProblemAndKeepsTheRow(): void
    {
        $owner = self::principalId();
        $tenant = StoredTenants::create(self::getContainer(), owner: $owner);
        StoredTenants::addOwner(self::getContainer(), $tenant, $this->coOwner);
        $client = self::getContainer()->get(RecordingHttpClient::class);
        self::assertInstanceOf(RecordingHttpClient::class, $client);
        $client->before = static fn(string $url): null => str_ends_with($url, '/write') ? throw new TransportException('No answer.') : null;

        $failure = $this->removeOwner($tenant, $owner);

        $client->before = null;

        self::assertInstanceOf(OpenFgaUnavailable::class, $failure);
        self::assertEqualsCanonicalizing([['user_id' => $owner->toRfc4122(), 'role' => 'owner'], ['user_id' => $this->coOwner->toRfc4122(), 'role' => 'owner']], TenancyRows::membershipsOf($tenant->toRfc4122()));
        $problems = self::getContainer()->get(ProblemDetailsListener::class);
        self::assertInstanceOf(ProblemDetailsListener::class, $problems);
        self::assertSame(503, $problems->problem($failure)->status);
    }

    /**
     * A principal id, a UUIDv5 as the cell derives it from a subject, which the audit of a permission change names.
     */
    private static function principalId(): Uuid
    {
        return Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), Uuid::v4()->toRfc4122());
    }

    /**
     * Dispatches the removal of the membership of the owner by the other owner inside their tenant and, when asked, aborts the transaction
     * after the command, so that its commit fails.
     */
    private function removeOwner(Ulid $tenant, Uuid $owner, bool $failTheCommit = false): ?Throwable
    {
        $container = self::getContainer();
        $context = $container->get(TenantContext::class);
        $transaction = $container->get(TenantTransaction::class);
        $commands = $container->get(CommandBus::class);
        $connection = $container->get('doctrine.dbal.default_connection');
        $remover = Principal::user($this->coOwner);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(CommandBus::class, $commands);
        self::assertInstanceOf(Connection::class, $connection);

        $context->reset();
        $context->enter($tenant);
        try {
            $transaction->run(static function () use ($commands, $connection, $tenant, $owner, $remover, $failTheCommit): void {
                $commands->dispatch(new RemoveMemberCommand($remover, $tenant, $owner));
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
            $context->reset();
        }

        return null;
    }
}
