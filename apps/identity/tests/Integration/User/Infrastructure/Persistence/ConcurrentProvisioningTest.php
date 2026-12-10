<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\User\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\User\Infrastructure\Persistence\DoctrineUserRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Ten first calls of the login hook for one subject, each in a process and a database session of its own, released
 * at the same moment by an advisory lock that this test holds while they wait for it.
 */
#[CoversClass(DoctrineUserRepository::class)]
final class ConcurrentProvisioningTest extends KernelTestCase
{
    private const int CALLERS = 10;
    private const int WAIT_SECONDS = 60;

    public function testTenConcurrentFirstLoginHooksLeaveOneRecord(): void
    {
        $connection = $this->connection();
        $subject = Uuid::v4()->toRfc4122();
        $lock = random_int(1, 2 ** 31 - 1);
        $connection->executeQuery('SELECT pg_advisory_lock(CAST(? AS BIGINT))', [$lock]);
        $callers = [];
        try {
            for ($i = 0; $i < self::CALLERS; ++$i) {
                $callers[] = $this->start($subject, $lock);
            }
            $waiting = $this->waiting($connection, $lock);
        } finally {
            $connection->executeQuery('SELECT pg_advisory_unlock(CAST(? AS BIGINT))', [$lock]);
        }
        if (self::CALLERS !== $waiting) {
            $outputs = array_map(fn(array $caller): string => $this->finish($caller)['output'], $callers);
            self::fail(sprintf("%d of %d callers waited for the lock:\n%s", $waiting, self::CALLERS, implode("\n", $outputs)));
        }

        $principalIds = [];
        foreach ($callers as $caller) {
            $answer = $this->finish($caller);
            self::assertSame(200, $answer['status'], $answer['output']);
            $principalIds[] = $answer['principalId'];
        }

        $principalId = array_values(array_unique($principalIds));
        self::assertCount(1, $principalId);
        self::assertSame(1, $connection->fetchOne('SELECT count(*) FROM app_user WHERE principal_id = ?', [$principalId[0]]));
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
     * How many sessions wait for the lock once all callers do, or when the time is up.
     */
    private function waiting(Connection $connection, int $lock): int
    {
        $deadline = time() + self::WAIT_SECONDS;
        do {
            $waiting = $connection->fetchOne(<<<'SQL'
                    SELECT count(*) FROM pg_locks
                    WHERE locktype = 'advisory' AND classid = 0 AND objid::bigint = ? AND objsubid = 1 AND NOT granted
                SQL, [$lock]);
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
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager->getConnection();
    }
}
