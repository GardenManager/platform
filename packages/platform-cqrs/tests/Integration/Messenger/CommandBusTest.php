<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Integration\Messenger;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Tests\Fixture\AllowingChecker;
use GardenManager\Platform\Cqrs\Tests\Fixture\Handler\RecordProbeHandler;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\RecordProbeCommand;
use GardenManager\Platform\Cqrs\Tests\Fixture\TestKernel;
use GardenManager\Platform\Cqrs\Tests\Fixture\TransactionCounter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Uid\Ulid;

/**
 * Runs the command bus against platform_test: the owner creates the table, the bus writes as platform_app.
 */
#[CoversClass(CommandBus::class)]
final class CommandBusTest extends TestCase
{
    private Connection $owner;
    private TestKernel $kernel;

    protected function setUp(): void
    {
        $url = getenv('PLATFORM_TEST_OWNER_DATABASE_URL');
        if (!is_string($url) || '' === $url) {
            self::fail('PLATFORM_TEST_OWNER_DATABASE_URL is not set; run the tests through make test.');
        }
        $this->owner = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $this->owner->executeStatement(sprintf(
            'CREATE TABLE IF NOT EXISTS %s (id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY, note text NOT NULL)',
            RecordProbeHandler::TABLE,
        ));
        $this->owner->executeStatement('TRUNCATE ' . RecordProbeHandler::TABLE);
        $this->kernel = new TestKernel('test', AllowingChecker::class);
        $this->kernel->boot();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        $this->owner->close();
    }

    public function testCommitsOnceWhenTheHandlerSucceeds(): void
    {
        $this->bus()->dispatch(new RecordProbeCommand(Principal::service('identity'), new Ulid(), 'kept'));

        self::assertSame([1, 1, 0], $this->transactions());
        self::assertSame(['kept'], $this->owner->fetchFirstColumn('SELECT note FROM ' . RecordProbeHandler::TABLE));
    }

    public function testRollsBackWhenTheHandlerFails(): void
    {
        try {
            $this->bus()->dispatch(new RecordProbeCommand(Principal::service('identity'), new Ulid(), 'dropped', fail: true));
            self::fail('The handler did not fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('The handler failed after writing.', $exception->getMessage());
        }

        self::assertSame([1, 0, 1], $this->transactions());
        self::assertSame([], $this->owner->fetchFirstColumn('SELECT note FROM ' . RecordProbeHandler::TABLE));
    }

    private function bus(): CommandBus
    {
        $bus = $this->kernel->getContainer()->get(CommandBus::class);
        self::assertInstanceOf(CommandBus::class, $bus);

        return $bus;
    }

    /**
     * @return array{int, int, int} begun, committed and rolled back
     */
    private function transactions(): array
    {
        $counter = $this->kernel->getContainer()->get(TransactionCounter::class);
        self::assertInstanceOf(TransactionCounter::class, $counter);

        return [$counter->begun, $counter->committed, $counter->rolledBack];
    }
}
