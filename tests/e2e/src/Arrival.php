<?php

declare(strict_types=1);

namespace GardenManager\E2e;

use PHPUnit\Framework\Assert;

/**
 * Waits for what the stack delivers asynchronously, such as an audit entry or a trace, within the arrival bound of the
 * run.
 */
final class Arrival
{
    private const int POLL_MICROSECONDS = 500_000;

    /**
     * Calls $probe until it returns something other than null, and returns that; fails the test with the message of
     * $missing, given the seconds waited, once E2E_ARRIVAL_SECONDS passed without it.
     *
     * @template T
     *
     * @param callable(): (T|null) $probe
     * @param callable(int): string $missing
     *
     * @return T
     */
    public static function await(callable $probe, callable $missing): mixed
    {
        $seconds = Environment::arrivalSeconds();
        $deadline = microtime(true) + $seconds;
        while (true) {
            $arrived = $probe();
            if (null !== $arrived) {
                return $arrived;
            }
            if (microtime(true) >= $deadline) {
                Assert::fail($missing($seconds));
            }
            usleep(self::POLL_MICROSECONDS);
        }
    }
}
