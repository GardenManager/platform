<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Integration;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Persistence\Dbal\TenantTransactionConnection;
use GardenManager\Platform\Persistence\Dbal\TenantTransactionStatement;
use GardenManager\Platform\Persistence\Exception\StatementOutsideTransaction;
use GardenManager\Platform\Persistence\Exception\TransactionAlreadyOpen;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Persistence\Tests\Fixture\Database;
use GardenManager\Platform\Persistence\Tests\Fixture\Entity\Probe;
use GardenManager\Platform\Persistence\Tests\Fixture\TestKernel;
use GardenManager\Platform\Tenancy\TenantContext;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * The tenant connection outside a request: the guard, and run() as a consumer of messages, a command or a test uses it.
 */
#[CoversClass(TenantTransaction::class)]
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
