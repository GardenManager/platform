<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Http;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Persistence\TenantTransaction;
use PHPUnit\Framework\Assert;
use RuntimeException;

/**
 * Callers of concurrent-post.php, each in a process and a database session of its own, which an advisory lock the
 * test holds releases at the same moment. The row that the test inserts in a transaction it keeps open stops each of
 * them at its own insert, and its rollback lets them race. The session-level lock outlives that rollback, so a
 * transaction of its own releases it when the test fails early.
 */
trait ConcurrentCallers
{
    private static int $callers = 10;
    private static int $waitSeconds = 60;

    /**
     * Holds the open transaction in which $block inserts the row the callers wait for, starts them, and rolls back
     * once all of them wait at their insert.
     *
     * @param list<string>                     $arguments of concurrent-post.php after the lock
     * @param callable(Connection): (int|string) $block
     *
     * @return list<array{status: int, replayed: string|null, body: array<array-key, mixed>, output: string}>
     */
    private static function race(Connection $connection, TenantTransaction $transaction, callable $block, string $path, string $subject, array $arguments): array
    {
        $lock = random_int(1, 2 ** 31 - 1);
        $transaction->begin();
        $connection->executeQuery('SELECT pg_advisory_lock(CAST(? AS BIGINT))', [$lock]);
        $locked = true;
        $callers = [];
        $atTheInsert = 0;
        try {
            $block($connection);
            for ($i = 0; $i < self::$callers; ++$i) {
                $callers[] = self::start([$path, $subject, (string) $lock, ...$arguments]);
            }
            $atTheLock = self::waiting($connection, <<<'SQL'
                    SELECT count(*) FROM pg_locks
                    WHERE locktype = 'advisory' AND classid = 0 AND objid::bigint = ? AND objsubid = 1 AND NOT granted
                SQL, [$lock]);
            if (self::$callers === $atTheLock) {
                $connection->executeQuery('SELECT pg_advisory_unlock(CAST(? AS BIGINT))', [$lock]);
                $locked = false;
                $atTheInsert = self::waiting($connection, <<<'SQL'
                        SELECT count(*) FROM pg_locks
                        WHERE locktype = 'transactionid' AND NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid))
                    SQL, []);
            }
        } finally {
            $transaction->rollBack();
            if ($locked) {
                $transaction->run(static fn(): mixed => $connection->executeQuery('SELECT pg_advisory_unlock(CAST(? AS BIGINT))', [$lock]));
            }
        }
        $answers = array_map(self::finish(...), $callers);
        if (self::$callers !== $atTheInsert) {
            Assert::fail(sprintf("%d of %d callers waited for the lock, %d for the insert:\n%s", $atTheLock, self::$callers, $atTheInsert, implode("\n", array_column($answers, 'output'))));
        }

        return $answers;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{process: resource, stdout: resource, stderr: resource}
     */
    private static function start(array $arguments): array
    {
        $environment = ['APP_ENV' => 'test', 'SHELL_VERBOSITY' => '-1'] + getenv();
        $process = proc_open([PHP_BINARY, __DIR__ . '/concurrent-post.php', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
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
    private static function waiting(Connection $connection, string $count, array $parameters): int
    {
        $deadline = time() + self::$waitSeconds;
        do {
            $waiting = $connection->fetchOne($count, $parameters);
            $waiting = is_int($waiting) ? $waiting : 0;
            if (self::$callers === $waiting) {
                return $waiting;
            }
            usleep(50_000);
        } while (time() < $deadline);

        return $waiting;
    }

    /**
     * @param array{process: resource, stdout: resource, stderr: resource} $caller
     *
     * @return array{status: int, replayed: string|null, body: array<array-key, mixed>, output: string}
     */
    private static function finish(array $caller): array
    {
        $stdout = (string) stream_get_contents($caller['stdout']);
        $stderr = (string) stream_get_contents($caller['stderr']);
        fclose($caller['stdout']);
        fclose($caller['stderr']);
        proc_close($caller['process']);

        $answer = json_decode($stdout, true);
        $body = is_array($answer) && is_string($answer['body'] ?? null) ? json_decode($answer['body'], true) : null;

        return [
            'status' => is_array($answer) && is_int($answer['status'] ?? null) ? $answer['status'] : 0,
            'replayed' => is_array($answer) && is_string($answer['replayed'] ?? null) ? $answer['replayed'] : null,
            'body' => is_array($body) ? $body : [],
            'output' => $stdout . $stderr,
        ];
    }
}
