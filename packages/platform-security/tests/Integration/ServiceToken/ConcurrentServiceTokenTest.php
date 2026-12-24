<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Tests\Integration\ServiceToken;

use GardenManager\Platform\Security\ServiceToken\ServiceAccessTokens;
use GardenManager\Platform\Security\Tests\Fixture\ServiceTokens;
use GardenManager\Platform\Security\Tests\Fixture\TestValkey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

/**
 * Processes of one service that need its access token at the same time, against a provider that counts its requests.
 */
#[CoversClass(ServiceAccessTokens::class)]
final class ConcurrentServiceTokenTest extends TestCase
{
    private const int PROCESSES = 8;
    private const int NOW = 1798000000;

    public function testATokenIsFetchedOncePerLifetimeUnderParallelLoad(): void
    {
        $clientId = 'service-' . bin2hex(random_bytes(8));
        $valkey = TestValkey::connection();
        try {
            foreach (['at the first call' => [0, 1], 'while it is fresh' => [269, 1], 'once it is due' => [270, 2]] as $when => [$seconds, $expected]) {
                $requested = $valkey->get($clientId . ':requests');
                $answers = $this->race($clientId, self::NOW + $seconds);

                self::assertSame(array_fill(0, 2 * self::PROCESSES, 'token-' . $expected), array_merge(...array_column($answers, 'tokens')), $when);
                if ((string) $expected !== $requested) {
                    self::assertLessThan(min(array_column($answers, 'finished')), max(array_column($answers, 'started')), 'the processes did not overlap ' . $when);
                }
                self::assertSame((string) $expected, $valkey->get($clientId . ':requests'), $when);
            }
        } finally {
            $valkey->del($clientId . ':requests', ServiceTokens::store($valkey, new MockClock(), $clientId)->name);
        }
    }

    /**
     * @return non-empty-list<array{tokens: list<string>, started: float, finished: float}>
     */
    private function race(string $clientId, int $time): array
    {
        $valkey = TestValkey::connection();
        $run = 'platform-security-test:' . bin2hex(random_bytes(8));
        $processes = [];
        $answers = [];
        try {
            for ($i = 0; $i < self::PROCESSES; ++$i) {
                $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/Fixture/request-service-token.php', $clientId, $run, (string) $time], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                if (!is_resource($process) || !is_resource($pipes[1] ?? null) || !is_resource($pipes[2] ?? null)) {
                    throw new RuntimeException('A process did not start.');
                }
                $processes[] = [$process, $pipes[1], $pipes[2]];
            }
            $deadline = time() + 30;
            while ((string) self::PROCESSES !== $valkey->get($run . ':waiting') && time() < $deadline) {
                usleep(5_000);
            }
            $valkey->set($run . ':open', '1', ['EX' => 60]);
            foreach ($processes as [$process, $stdout, $stderr]) {
                $output = (string) stream_get_contents($stdout);
                $errors = (string) stream_get_contents($stderr);
                proc_close($process);
                $answer = json_decode($output, true);
                self::assertIsArray($answer, $output . $errors);
                $answers[] = $answer;
            }
        } finally {
            $valkey->del($run . ':waiting', $run . ':open');
        }

        /** @var non-empty-list<array{tokens: list<string>, started: float, finished: float}> $answers */
        return $answers;
    }
}
