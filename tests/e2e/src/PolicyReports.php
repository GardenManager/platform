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
     * Those of this minute and the one before.
     */
    public static function count(): int
    {
        $valkey = new \Redis();
        $valkey->connect(Environment::get('VALKEY_HOST'));
        $minute = intdiv(time(), 60);

        return array_sum(array_map(static function (int $minute) use ($valkey): int {
            $count = $valkey->get(self::PREFIX . $minute);

            return is_numeric($count) ? (int) $count : 0;
        }, [$minute - 1, $minute]));
    }
}
