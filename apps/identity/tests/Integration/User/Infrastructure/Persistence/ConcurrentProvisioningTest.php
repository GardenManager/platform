<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\User\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tests\Fixture\Tenancy\TenancyRows;
use GardenManager\Identity\User\Infrastructure\Persistence\DoctrineUserRepository;
use GardenManager\Platform\Audit\Doctrine\EntityAudit;
use GardenManager\Platform\Audit\Testing\CommandFlush;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Security\PrincipalIdFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Uid\Uuid;

/**
 * Ten first calls of the login hook for one subject, each in a process and a database session of its own. An advisory
 * lock that this test holds releases them at the same moment. The record this test inserts in a transaction it keeps
 * open stops each of them at its own insert, and its rollback lets them race for the record. The session-level lock
 * outlives that rollback, so a transaction of its own releases it when the test fails early.
 */
#[CoversClass(DoctrineUserRepository::class)]
final class ConcurrentProvisioningTest extends KernelTestCase
{
    private const int CALLERS = 10;
    private const int WAIT_SECONDS = 60;
    private const string AT_THE_LOCK = <<<'SQL'
            SELECT count(*) FROM pg_locks
            WHERE locktype = 'advisory' AND classid = 0 AND objid::bigint = ? AND objsubid = 1 AND NOT granted
        SQL;
    private const string AT_THE_INSERT = <<<'SQL'
            SELECT count(*) FROM pg_locks
            WHERE locktype = 'transactionid' AND NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid))
        SQL;

    public function testTenConcurrentFirstLoginHooksLeaveOneRecord(): void
    {
        $connection = $this->connection();
        $subject = Uuid::v4()->toRfc4122();
        $principalId = $this->principalIds()->fromSubject($subject);
        $lock = random_int(1, 2 ** 31 - 1);
        $transaction = $this->transaction();
        $transaction->begin();
        $connection->executeQuery('SELECT pg_advisory_lock(CAST(? AS BIGINT))', [$lock]);
        $locked = true;
        $callers = [];
        $atTheInsert = 0;
        try {
            CommandFlush::run(self::getContainer(), function () use ($principalId): void {
                new DoctrineUserRepository($this->entityManager(), new NativeClock(), $this->audit())->provision($principalId, null, null);
            });
            for ($i = 0; $i < self::CALLERS; ++$i) {
                $callers[] = $this->start($subject, $lock);
            }
            $atTheLock = $this->waiting($connection, self::AT_THE_LOCK, [$lock]);
            if (self::CALLERS === $atTheLock) {
                $connection->executeQuery('SELECT pg_advisory_unlock(CAST(? AS BIGINT))', [$lock]);
                $locked = false;
                $atTheInsert = $this->waiting($connection, self::AT_THE_INSERT, []);
            }
        } finally {
            $transaction->rollBack();
            if ($locked) {
                $transaction->run(static fn(): mixed => $connection->executeQuery('SELECT pg_advisory_unlock(CAST(? AS BIGINT))', [$lock]));
            }
        }
        if (self::CALLERS !== $atTheInsert) {
            $outputs = array_map(fn(array $caller): string => $this->finish($caller)['output'], $callers);
            self::fail(sprintf("%d of %d callers waited for the lock, %d for the insert:\n%s", $atTheLock, self::CALLERS, $atTheInsert, implode("\n", $outputs)));
        }

        foreach ($callers as $caller) {
            $answer = $this->finish($caller);
            self::assertSame(200, $answer['status'], $answer['output']);
            self::assertSame($principalId->toRfc4122(), $answer['principalId']);
        }
        self::assertSame(1, $transaction->run(static fn(): mixed => $connection->fetchOne('SELECT count(*) FROM app_user WHERE principal_id = ?', [$principalId->toRfc4122()])));
        self::assertSame(['create identity.user'], TenancyRows::cellChangesOf($principalId), 'Only the login hook that stored the record audits it.');
    }

    /**
     * @return array{process: resource, stdout: resource, stderr: resource}
     */
    private function start(string $subject, int $lock): array
    {
        $script = dirname(__DIR__, 4) . '/Fixture/User/start-session.php';
        $environment = ['APP_ENV' => 'test', 'SHELL_VERBOSITY' => '-1'] + getenv();
        $process = proc_open([PHP_BINARY, $script, $subject, (string) $lock], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        if (!is_resource($process) || !is_resource($pipes[1] ?? null) || !is_resource($pipes[2] ?? null)) {
            throw new RuntimeException('A caller did not start.');
        }

        return ['process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
    }

    /**
     * How many sessions the count query finds once it finds all callers, or when the time is up.
     *
     * @param list<mixed> $parameters
     */
    private function waiting(Connection $connection, string $count, array $parameters): int
    {
        $deadline = time() + self::WAIT_SECONDS;
        do {
            $waiting = $connection->fetchOne($count, $parameters);
            $waiting = is_int($waiting) ? $waiting : 0;
            if (self::CALLERS === $waiting) {
                return $waiting;
            }
            usleep(50_000);
        } while (time() < $deadline);

        return $waiting;
    }

    /**
     * @param array{process: resource, stdout: resource, stderr: resource} $caller
     *
     * @return array{status: int, principalId: string, output: string}
     */
    private function finish(array $caller): array
    {
        $stdout = (string) stream_get_contents($caller['stdout']);
        $stderr = (string) stream_get_contents($caller['stderr']);
        fclose($caller['stdout']);
        fclose($caller['stderr']);
        proc_close($caller['process']);
        $output = $stdout . $stderr;

        $answer = json_decode($stdout, true);
        $body = is_array($answer) && is_string($answer['body'] ?? null) ? json_decode($answer['body'], true) : null;

        return [
            'status' => is_array($answer) && is_int($answer['status'] ?? null) ? $answer['status'] : 0,
            'principalId' => is_array($body) && is_string($body['principalId'] ?? null) ? $body['principalId'] : '',
            'output' => $output,
        ];
    }

    private function connection(): Connection
    {
        return $this->entityManager()->getConnection();
    }

    private function transaction(): TenantTransaction
    {
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantTransaction::class, $transaction);

        return $transaction;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function principalIds(): PrincipalIdFactory
    {
        $cellNamespace = $_SERVER['CELL_NAMESPACE'] ?? null;
        self::assertIsString($cellNamespace);

        return new PrincipalIdFactory($cellNamespace);
    }

    private function audit(): EntityAudit
    {
        $audit = self::getContainer()->get(EntityAudit::class);
        self::assertInstanceOf(EntityAudit::class, $audit);

        return $audit;
    }
}
