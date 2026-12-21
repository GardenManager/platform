<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Console;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\OpenFgaTenancyAccess;
use GardenManager\Identity\Tenancy\Infrastructure\Console\ReconcileAccessCommand;
use GardenManager\Identity\Tenancy\Infrastructure\Observability\AccessDriftMetrics;
use GardenManager\Identity\Tenancy\Infrastructure\Persistence\SystemAccessGrants;
use GardenManager\Identity\Tests\Fixture\Authorization\TupleReads;
use GardenManager\Identity\Tests\Fixture\Http\RecordsSpans;
use GardenManager\Identity\Tests\Fixture\Tenancy\StoredTenants;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Platform\Audit\Testing\CommandFlush;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\Persistence\Exception\AbortedTransaction;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * The reconcile of the authorization tuples of identity against the OpenFGA of the test run and every row of the test
 * database, and a revocation whose commit failed. A first run repairs what the other tests of the run left.
 */
#[CoversClass(ReconcileAccessCommand::class)]
#[CoversClass(SystemAccessGrants::class)]
#[CoversClass(AccessDriftMetrics::class)]
#[CoversClass(OpenFgaTenancyAccess::class)]
final class ReconcileAccessCommandTest extends KernelTestCase
{
    use RecordsSpans;

    protected function setUp(): void
    {
        CapturedLog::clear();
    }

    public function testItWritesAMissingTupleDeletesASurplusOneAndTheDriftShowsBothOnceThenNothing(): void
    {
        $owner = Uuid::v4();
        $tenant = StoredTenants::create(self::getContainer(), owner: $owner);
        $tenantObject = 'tenant:' . $tenant;
        $ownerTuple = new TupleKey('user:' . $owner->toRfc4122(), 'owner', $tenantObject);
        $surplus = new TupleKey('user:' . Uuid::v4()->toRfc4122(), 'member', $tenantObject);
        self::assertSame(Command::SUCCESS, $this->reconcile()[0]->getStatusCode());
        self::client()->write([$surplus], [$ownerTuple]);
        CapturedLog::clear();

        [$repairing, $drift] = $this->reconcile();

        self::assertSame(Command::SUCCESS, $repairing->getStatusCode(), $repairing->getDisplay());
        self::assertSame(sprintf("Repaired %s: wrote 1 and deleted 1 tuple(s).\n", $tenantObject), $repairing->getDisplay());
        self::assertSame(['missing' => 1, 'surplus' => 1], $drift);
        self::assertContains($ownerTuple->toString(), TupleReads::of(self::getContainer(), $tenantObject));
        self::assertNotContains($surplus->toString(), TupleReads::of(self::getContainer(), $tenantObject));
        self::assertSame(['The reconcile wrote 1 missing and deleted 1 surplus authorization tuple(s).'], CapturedLog::messages('warning'));

        [$next, $none] = $this->reconcile();

        self::assertSame(Command::SUCCESS, $next->getStatusCode(), $next->getDisplay());
        self::assertSame("Every authorization tuple of identity is in step with its rows.\n", $next->getDisplay());
        self::assertSame(['missing' => 0, 'surplus' => 0], $none);
    }

    public function testATupleOfAnObjectThatNoRowCanNameIsDeleted(): void
    {
        $this->reconcile();
        $stray = new TupleKey('user:' . Uuid::v4()->toRfc4122(), 'owner', 'tenant:' . strtolower((string) new Ulid()));
        self::client()->write([$stray]);

        [$tester, $drift] = $this->reconcile();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(['missing' => 0, 'surplus' => 1], $drift);
        self::assertSame([], TupleReads::of(self::getContainer(), $stray->object));
    }

    public function testARevocationWhoseCommitFailedKeepsTheAccessRemovedUntilTheReconcileWritesItAgain(): void
    {
        $owner = Uuid::v4();
        $tenant = StoredTenants::create(self::getContainer(), owner: $owner);
        $user = 'user:' . $owner->toRfc4122();
        self::assertTrue(TupleReads::holds(self::getContainer(), $user, 'owner', 'tenant:' . $tenant));

        $failure = $this->removeOwnerAndFailTheCommit($tenant);

        self::assertInstanceOf(AbortedTransaction::class, $failure);
        self::assertSame([['user_id' => $owner->toRfc4122(), 'role' => 'owner']], TenancyRows::membershipsOf($tenant->toRfc4122()));
        self::assertFalse(TupleReads::holds(self::getContainer(), $user, 'owner', 'tenant:' . $tenant), 'The access stays removed.');

        [$tester] = $this->reconcile();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertTrue(TupleReads::holds(self::getContainer(), $user, 'owner', 'tenant:' . $tenant), 'The reconcile restored what the row still grants.');
    }

    public function testAnOpenFgaThatDoesNotAnswerFailsTheRunWithAnError(): void
    {
        $apiUrl = $_SERVER['OPENFGA_API_URL'] ?? null;
        self::assertIsString($apiUrl);
        $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = 'http://127.0.0.1:9';
        try {
            [$tester] = $this->reconcile();
        } finally {
            $_SERVER['OPENFGA_API_URL'] = $_ENV['OPENFGA_API_URL'] = $apiUrl;
        }

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringStartsWith('The reconcile failed: ', $tester->getDisplay());
        self::assertCount(1, CapturedLog::messages('error'));
        self::assertStringStartsWith('The reconcile of the authorization tuples failed: ', CapturedLog::messages('error')[0]);
    }

    /**
     * Removes the owner membership and deletes its tuple before the commit, as a command that removes a membership
     * would, and then fails the commit.
     */
    private function removeOwnerAndFailTheCommit(Ulid $tenant): ?Throwable
    {
        $container = self::getContainer();
        $context = $container->get(TenantContext::class);
        $transaction = $container->get(TenantTransaction::class);
        $memberships = $container->get(MembershipRepository::class);
        $access = $container->get(TenancyAccess::class);
        $entityManager = $container->get('doctrine.orm.entity_manager');
        $connection = $container->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        self::assertInstanceOf(MembershipRepository::class, $memberships);
        self::assertInstanceOf(TenancyAccess::class, $access);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        self::assertInstanceOf(Connection::class, $connection);

        $context->enter($tenant);
        try {
            $transaction->run(static function () use ($container, $memberships, $access, $entityManager, $connection, $tenant): void {
                $owners = $memberships->ofTenantForShare($tenant);
                self::assertCount(1, $owners);
                CommandFlush::run($container, static function () use ($entityManager, $owners): void {
                    $entityManager->remove($owners[0]);
                });
                $access->revokeNow($owners[0]);
                try {
                    $connection->executeStatement('SELECT 1 / 0');
                } catch (Throwable) {
                }
            });
        } catch (Throwable $failure) {
            return $failure;
        } finally {
            $entityManager->clear();
            $context->reset();
        }

        return null;
    }

    /**
     * Runs the reconcile in a kernel of its own, with the metrics recorded.
     *
     * @return array{CommandTester, array<string, float|int>} the run and its drift by kind
     */
    private function reconcile(): array
    {
        self::ensureKernelShutdown();
        $metrics = RecordedMetrics::start();
        try {
            $tester = new CommandTester(new Application(self::bootKernel())->find('identity:authz:reconcile'));
            $tester->execute([]);
            $drift = [];
            foreach ($metrics->points(AccessDriftMetrics::DRIFT) as $point) {
                $kind = $point['attributes']['kind'] ?? null;
                self::assertIsString($kind);
                $drift[$kind] = $point['value'];
            }
        } finally {
            $metrics->stop();
        }
        ksort($drift);

        return [$tester, $drift];
    }

    private static function client(): OpenFgaClient
    {
        $client = self::getContainer()->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $client);

        return $client;
    }
}
