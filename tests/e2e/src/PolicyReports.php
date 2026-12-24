<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * The violation reports that web counts in the Valkey of the local stack.
 */
final class PolicyReports
{
    private const string PREFIX = 'web:csp-reports:';

    /**
     * Those that web counted from the minute of $since, a Unix time, on.
     */
    public static function countSince(int $since): int
    {
        $valkey = new \Redis();
        $valkey->connect(Environment::get('VALKEY_HOST'));

        return array_sum(array_map(static function (int $minute) use ($valkey): int {
            $count = $valkey->get(self::PREFIX . $minute);

            return is_numeric($count) ? (int) $count : 0;
        }, range(intdiv($since, 60), intdiv(time(), 60))));
    }
}
