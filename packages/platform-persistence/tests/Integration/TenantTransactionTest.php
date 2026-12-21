<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Integration;

use ArrayObject;
use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Platform\Persistence\Dbal\TenantConnection;
use GardenManager\Platform\Persistence\Dbal\TenantTransactionConnection;
use GardenManager\Platform\Persistence\Dbal\TenantTransactionStatement;
use GardenManager\Platform\Persistence\Exception\AbortedTransaction;
use GardenManager\Platform\Persistence\Exception\StatementOutsideTransaction;
use GardenManager\Platform\Persistence\Exception\TenantResultCache;
use GardenManager\Platform\Persistence\Exception\TransactionAlreadyOpen;
use GardenManager\Platform\Persistence\PlatformPersistenceBundle;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Persistence\Tests\Fixture\Database;
use GardenManager\Platform\Persistence\Tests\Fixture\Dbal\FailingRollBackMiddleware;
use GardenManager\Platform\Persistence\Tests\Fixture\Entity\Probe;
use GardenManager\Platform\Persistence\Tests\Fixture\InvalidSetting;
use GardenManager\Platform\Persistence\Tests\Fixture\RecordingLogger;
use GardenManager\Platform\Persistence\Tests\Fixture\TestKernel;
use GardenManager\Platform\Tenancy\TenantContext;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * The tenant connection outside a request: the guard, and run() as a consumer of messages, a command or a test uses it.
 */
#[CoversClass(TenantTransaction::class)]
#[CoversClass(TenantConnection::class)]
#[CoversClass(TenantTransactionConnection::class)]
#[CoversClass(TenantTransactionStatement::class)]
final class TenantTransactionTest extends TestCase
{
    private Connection $owner;
    private TestKernel $kernel;

    protected function setUp(): void
    {
        $this->owner = Database::owner();
        $this->kernel = new TestKernel();
        $this->kernel->boot();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        $this->owner->close();
    }

    public function testADirectCacheLookupIsRefusedEvenOutsideATransaction(): void
    {
        $this->expectException(TenantResultCache::class);
        $this->connection()->executeCacheQuery('SELECT 1', [], [], new QueryCacheProfile(resultCache: new ArrayAdapter()));
    }

    public function testTheOrmCannotCacheAResultOnTheTenantConnection(): void
    {
        $manager = $this->kernel->getContainer()->get('doctrine.orm.default_entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $query = $manager->createQuery('SELECT p.id FROM ' . Probe::class . ' p');
        $query->setResultCache(new ArrayAdapter())->enableResultCache(60, 'probe');

        $this->expectException(TenantResultCache::class);
        $this->transaction()->run(static fn(): mixed => $query->getResult());
    }

    public function testAStatementOutsideATransactionThrowsAndNeverReachesTheDatabase(): void
    {
        try {
            $this->connection()->executeStatement("SELECT set_config('app.probe', 'reached', false)");
            self::fail('The statement ran outside a transaction.');
        } catch (StatementOutsideTransaction $exception) {
            self::assertSame(
                'The tenant connection refuses "SELECT set_config(\'app.probe\', \'reached\', false)" outside a transaction; run it inside a request or in TenantTransaction::run().',
                $exception->getMessage(),
            );
        }

        self::assertNull(Database::nativeValue($this->connection(), "SELECT current_setting('app.probe', true)"));
    }

    public function testAStatementPreparedInATransactionIsRefusedAfterItsCommit(): void
    {
        $statement = $this->transaction()->run(fn() => $this->connection()->prepare("SELECT set_config('app.probe', 'reached', false)"));

        $this->expectException(StatementOutsideTransaction::class);
        $statement->executeStatement();
    }

    public function testRunCommitsWhatItsWorkWrote(): void
    {
        $result = $this->transaction()->run(fn(): int|string => $this->connection()->insert(Probe::TABLE, ['id' => 'run', 'note' => 'committed']));

        self::assertSame(1, $result);
        self::assertSame(['committed'], $this->owner->fetchFirstColumn('SELECT note FROM ' . Probe::TABLE));
        self::assertFalse($this->transaction()->isOpen());
    }

    public function testRunRollsBackWhenItsWorkThrows(): void
    {
        $failure = self::failureOf(fn(): mixed => $this->transaction()->run(function (): never {
            $this->connection()->insert(Probe::TABLE, ['id' => 'run', 'note' => 'dropped']);

            throw new RuntimeException('The work failed after writing.');
        }));

        self::assertInstanceOf(RuntimeException::class, $failure);
        self::assertSame('The work failed after writing.', $failure->getMessage());

        self::assertSame(0, $this->owner->fetchOne('SELECT count(*) FROM ' . Probe::TABLE));
        self::assertFalse($this->transaction()->isOpen());
    }

    public function testRunFailsWhenItsWorkCaughtTheFailureOfAStatementOutsideASavepoint(): void
    {
        $failure = self::failureOf(function (): void {
            $this->transaction()->run(function (): bool {
                $this->connection()->insert(Probe::TABLE, ['id' => 'run', 'note' => 'written before the failure']);
                try {
                    $this->connection()->insert(Probe::TABLE, ['id' => 'run', 'note' => 'a duplicate']);
                } catch (UniqueConstraintViolationException) {
                    return false;
                }

                return true;
            });
        });

        self::assertInstanceOf(AbortedTransaction::class, $failure);
        self::assertFalse($this->transaction()->isOpen());
        self::assertFalse(Database::native($this->connection())->inTransaction());
        self::assertSame(0, $this->owner->fetchOne('SELECT count(*) FROM ' . Probe::TABLE));
    }

    public function testASettingThatFailsLeavesNoTransactionOpen(): void
    {
        $this->kernel->shutdown();
        $this->kernel = new TestKernel([InvalidSetting::class => [PlatformPersistenceBundle::TRANSACTION_SETTING_TAG => []]]);
        $this->kernel->boot();

        $failure = self::failureOf(function (): void {
            $this->transaction()->begin();
        });

        self::assertInstanceOf(DriverException::class, $failure);
        self::assertStringContainsString('probe_without_prefix', $failure->getMessage());
        self::assertFalse($this->transaction()->isOpen());
        self::assertFalse(Database::native($this->connection())->inTransaction());
    }

    public function testARollbackThatFailsClosesTheConnection(): void
    {
        $url = getenv('PLATFORM_TEST_DATABASE_URL');
        self::assertIsString($url);
        $configuration = new Configuration();
        $configuration->setMiddlewares([new FailingRollBackMiddleware()]);
        $connection = DriverManager::getConnection(['wrapperClass' => TenantConnection::class] + new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url), $configuration);
        self::assertInstanceOf(TenantConnection::class, $connection);
        $logger = new RecordingLogger();
        $transaction = new TenantTransaction($connection, $logger);
        $transaction->begin();

        self::assertTrue($transaction->rollBack());
        self::assertFalse($connection->isTransactionActive());
        self::assertFalse($connection->isConnected());
        self::assertSame(['The rollback on the tenant connection failed; the connection is closed.'], $logger->messages('warning'));
    }

    public function testRunTakesTheTenantAConsumerEntered(): void
    {
        $tenant = new Ulid();
        $this->context()->enter($tenant);

        $setting = $this->transaction()->run(fn(): mixed => $this->connection()->fetchOne("SELECT current_setting('app.tenant_id', true)"));

        self::assertSame($tenant->toRfc4122(), $setting);
    }

    public function testRunWithoutATenantHasAnEmptySetting(): void
    {
        self::assertSame('', $this->transaction()->run(fn(): mixed => $this->connection()->fetchOne("SELECT current_setting('app.tenant_id', true)")));
    }

    public function testAReadOnlyRunRefusesAWrite(): void
    {
        $this->expectExceptionMessageIsOrContains('cannot execute INSERT in a read-only transaction');

        $this->transaction()->run(fn(): int|string => $this->connection()->insert(Probe::TABLE, ['id' => 'run', 'note' => 'refused']), readOnly: true);
    }

    public function testNoTenantTransactionBeginsInsideAnotherTransaction(): void
    {
        $this->connection()->beginTransaction();

        try {
            $this->transaction()->begin();
            self::fail('A tenant transaction began inside another.');
        } catch (TransactionAlreadyOpen) {
            self::assertSame(1, $this->connection()->getTransactionNestingLevel());
        } finally {
            $this->connection()->rollBack();
        }
    }

    public function testATransactionOfTheOrmInsideTheTenantTransactionIsASavepoint(): void
    {
        $this->transaction()->run(function (): void {
            $this->connection()->transactional(fn(Connection $connection): int|string => $connection->insert(Probe::TABLE, ['id' => 'nested', 'note' => 'kept']));
            self::assertSame(1, $this->connection()->getTransactionNestingLevel());
        });

        self::assertSame(['kept'], $this->owner->fetchFirstColumn('SELECT note FROM ' . Probe::TABLE));
    }

    public function testACallbackRunsOnceTheTransactionCommittedAndOnlyOnce(): void
    {
        $seen = new ArrayObject();
        $this->transaction()->run(function () use ($seen): void {
            $this->connection()->insert(Probe::TABLE, ['id' => 'after', 'note' => 'committed']);
            $this->transaction()->afterCommit(function () use ($seen): void {
                $seen[] = [$this->transaction()->isOpen(), $this->owner->fetchFirstColumn('SELECT note FROM ' . Probe::TABLE)];
            });
            self::assertCount(0, $seen);
        });

        self::assertSame([[false, ['committed']]], $seen->getArrayCopy());
        $this->transaction()->run(static fn(): null => null);
        self::assertCount(1, $seen);
    }

    public function testARollbackDiscardsTheCallbacksOfItsTransaction(): void
    {
        $ran = new ArrayObject();
        self::failureOf(function () use ($ran): void {
            $this->transaction()->run(function () use ($ran): void {
                $this->transaction()->afterCommit(static function () use ($ran): void {
                    $ran[] = 'rolled back';
                });

                throw new RuntimeException('The work failed.');
            });
        });
        $this->transaction()->run(static fn(): null => null);

        self::assertCount(0, $ran);
    }

    public function testASavepointRolledBackDiscardsItsCallbacksAndAReleasedOneHandsThemOn(): void
    {
        $ran = new ArrayObject();
        $this->transaction()->run(function () use ($ran): void {
            $this->connection()->transactional(function () use ($ran): void {
                $this->transaction()->afterCommit(static function () use ($ran): void {
                    $ran[] = 'released';
                });
            });
            self::failureOf(fn(): mixed => $this->connection()->transactional(function () use ($ran): never {
                $this->transaction()->afterCommit(static function () use ($ran): void {
                    $ran[] = 'rolled back';
                });

                throw new RuntimeException('The savepoint failed.');
            }));
            self::assertCount(0, $ran);
        });

        self::assertSame(['released'], $ran->getArrayCopy());
    }

    public function testACommitThatFailsRunsNoCallback(): void
    {
        $ran = new ArrayObject();
        $failure = self::failureOf(function () use ($ran): void {
            $this->transaction()->run(function () use ($ran): void {
                $this->transaction()->afterCommit(static function () use ($ran): void {
                    $ran[] = 'aborted';
                });
                self::failureOf(fn(): mixed => $this->connection()->executeStatement('SELECT 1 / 0'));
            });
        });

        self::assertInstanceOf(AbortedTransaction::class, $failure);
        self::assertCount(0, $ran);
    }

    public function testACallbackThatThrowsIsLoggedAsAnErrorAndTheNextOnesStillRun(): void
    {
        $url = getenv('PLATFORM_TEST_DATABASE_URL');
        self::assertIsString($url);
        $connection = DriverManager::getConnection(['wrapperClass' => TenantConnection::class] + new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        self::assertInstanceOf(TenantConnection::class, $connection);
        $logger = new RecordingLogger();
        $transaction = new TenantTransaction($connection, $logger);
        $ran = new ArrayObject();

        $transaction->run(static function () use ($transaction, $ran): void {
            $transaction->afterCommit(static function (): never {
                throw new RuntimeException('The other store is down.');
            });
            $transaction->afterCommit(static function () use ($ran): void {
                $ran[] = 'after the failure';
            });
        });
        $connection->close();

        self::assertSame(['after the failure'], $ran->getArrayCopy());
        self::assertSame(['A callback after the commit of the tenant transaction failed.'], $logger->messages('error'));
    }

    public function testACallbackNeedsAnOpenTransaction(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('A callback after the commit needs an open transaction on the tenant connection.');

        $this->transaction()->afterCommit(static function (): void {});
    }

    public function testCommittingWithoutATenantTransactionFails(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('No tenant transaction is open to commit.');

        $this->transaction()->commit();
    }

    public function testRollingBackWithoutATransactionDoesNothing(): void
    {
        self::assertFalse($this->transaction()->rollBack());
    }

    private static function failureOf(callable $work): ?Throwable
    {
        try {
            $work();
        } catch (Throwable $exception) {
            return $exception;
        }

        return null;
    }

    private function connection(): Connection
    {
        $connection = $this->kernel->getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private function transaction(): TenantTransaction
    {
        $transaction = $this->kernel->getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantTransaction::class, $transaction);

        return $transaction;
    }

    private function context(): TenantContext
    {
        $context = $this->kernel->getContainer()->get(TenantContext::class);
        self::assertInstanceOf(TenantContext::class, $context);

        return $context;
    }
}
