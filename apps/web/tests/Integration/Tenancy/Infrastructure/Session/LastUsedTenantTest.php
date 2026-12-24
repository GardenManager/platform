<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Tenancy\Infrastructure\Session;

use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Of requests that open the first page of a tenant at the same time, one changes the last-used tenant.
 */
#[CoversClass(LastUsedTenant::class)]
final class LastUsedTenantTest extends TestCase
{
    private const string TENANT = '01JF3Q7X8Y9Z0A1B2C3D4E5F6G';
    private const string EARLIER_TENANT = '01JF3Q7X8Y9Z0A1B2C3D4E5FBN';
    private const int CALLERS = 4;
    private const int ROUNDS = 200;

    public function testOneOfTheCallsAtTheSameTimeChangesTheTenant(): void
    {
        $valkey = Valkey::connect();
        $run = 'web-test:switches:' . bin2hex(random_bytes(8));
        for ($round = 0; $round < self::ROUNDS; ++$round) {
            $valkey->setex(LastUsedTenant::PREFIX . $run . ':user-' . $round, 120, self::EARLIER_TENANT);
        }

        $callers = [];
        for ($i = 0; $i < self::CALLERS; ++$i) {
            $process = proc_open([PHP_BINARY, dirname(__DIR__, 4) . '/Fixture/concurrent-switches.php', $run, (string) self::CALLERS, (string) self::ROUNDS, self::TENANT], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($process) || !is_resource($pipes[1] ?? null) || !is_resource($pipes[2] ?? null)) {
                throw new RuntimeException('A caller did not start.');
            }
            $callers[] = [$process, $pipes[1], $pipes[2]];
        }
        $changed = [];
        foreach ($callers as [$process, $stdout, $stderr]) {
            $output = (string) stream_get_contents($stdout);
            $errors = (string) stream_get_contents($stderr);
            proc_close($process);
            $rounds = json_decode($output, true);
            self::assertIsArray($rounds, $output . $errors);
            array_push($changed, ...array_values($rounds));
        }
        sort($changed);

        self::assertSame(range(0, self::ROUNDS - 1), $changed);
    }
}
