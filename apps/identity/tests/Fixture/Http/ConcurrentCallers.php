<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Http;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Persistence\TenantTransaction;
use PHPUnit\Framework\Assert;
use RuntimeException;

/**
 * Callers of concurrent-request.php, each in a process and a database session of its own, which an advisory lock the
 * test holds releases at the same moment. The test holds a conflicting row or table lock
 * until every caller is blocked, then rolls back to let them race. The session-level lock outlives that rollback, so a
 * transaction of its own releases it when the test fails early.
 */
trait ConcurrentCallers
{
    private static int $waitSeconds = 60;

    /**
     * Starts the callers after $block has taken the lock they will wait for.
     *
     * @param string|non-empty-list<string> $path of every request, or one per request
     * @param string|non-empty-list<string> $subject One subject for ten requests, or one per request.
     * @param list<string>                     $arguments of concurrent-request.php after the lock
     * @param callable(Connection): (int|string) $block
     * @param string|non-empty-list<string> $method of every request, or one per request
     * @param string|non-empty-list<string|null>|null $body sent on the standard input: one for every request, or one per request
     *
     * @return list<array{status: int, replayed: string|null, body: array<array-key, mixed>, output: string}>
     */
    private static function race(Connection $connection, TenantTransaction $transaction, callable $block, string|array $path, string|array $subject, array $arguments, string|array|null $body = null, string|array $method = 'POST'): array
    {
        $lock = random_int(1, 2 ** 31 - 1);
        $transaction->begin();
        $connection->executeQuery('SELECT pg_advisory_lock(CAST(? AS BIGINT))', [$lock]);
        $locked = true;
        $callers = [];
        $subjects = is_string($subject) ? array_fill(0, 10, $subject) : $subject;
        $count = count($subjects);
        $atTheDatabase = 0;
        try {
            $block($connection);
            foreach ($subjects as $index => $caller) {
                $callers[] = self::start([is_array($method) ? $method[$index] ?? '' : $method, is_array($path) ? $path[$index] ?? '' : $path, $caller, (string) $lock, ...$arguments], is_array($body) ? $body[$index] ?? null : $body);
            }
            $atTheLock = self::waiting($connection, <<<'SQL'
                    SELECT count(*) FROM pg_locks
                    WHERE locktype = 'advisory' AND classid = 0 AND objid::bigint = ? AND objsubid = 1 AND NOT granted
                SQL, [$lock], $count);
            if ($count === $atTheLock) {
                $connection->executeQuery('SELECT pg_advisory_unlock(CAST(? AS BIGINT))', [$lock]);
                $locked = false;
                $atTheDatabase = self::blocked($connection, $count);
            }
        } finally {
            $transaction->rollBack();
            if ($locked) {
                $transaction->run(static fn(): mixed => $connection->executeQuery('SELECT pg_advisory_unlock(CAST(? AS BIGINT))', [$lock]));
            }
        }
        $answers = array_map(self::finish(...), $callers);
        if ($count !== $atTheDatabase) {
            Assert::fail(sprintf("%d of %d callers waited for the lock, %d at the database:\n%s", $atTheLock, $count, $atTheDatabase, implode("\n", array_column($answers, 'output'))));
        }

        return $answers;
    }

    /**
     * How many sessions wait for a lock that $connection holds, once $expected do or when the time is up.
     */
    private static function blocked(Connection $connection, int $expected): int
    {
        return self::waiting($connection, <<<'SQL'
                SELECT count(*) FROM pg_locks
                WHERE locktype IN ('transactionid', 'relation') AND NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid))
            SQL, [], $expected);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{process: resource, stdout: resource, stderr: resource}
     */
    private static function start(array $arguments, ?string $body): array
    {
        $environment = ['APP_ENV' => 'test', 'SHELL_VERBOSITY' => '-1'] + getenv();
        $process = proc_open([PHP_BINARY, __DIR__ . '/concurrent-request.php', ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        if (!is_resource($process) || !is_resource($pipes[0] ?? null) || !is_resource($pipes[1] ?? null) || !is_resource($pipes[2] ?? null)) {
            throw new RuntimeException('A caller did not start.');
        }

        if (null !== $body) {
            fwrite($pipes[0], $body);
        }
        fclose($pipes[0]);

        return ['process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
    }

    /**
     * How many sessions the count query finds once it finds all callers, or when the time is up.
     *
     * @param list<mixed> $parameters
     */
    private static function waiting(Connection $connection, string $count, array $parameters, int $expected): int
    {
        $deadline = time() + self::$waitSeconds;
        do {
            $waiting = $connection->fetchOne($count, $parameters);
            $waiting = is_int($waiting) ? $waiting : 0;
            if ($expected === $waiting) {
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
