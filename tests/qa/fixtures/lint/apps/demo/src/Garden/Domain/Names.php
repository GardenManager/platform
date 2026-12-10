<?php

declare(strict_types=1);

namespace Fixture\Demo\Garden\Domain;

final class Names
{
    /** @return list<string> */
    public static function trimmed(string ...$names): array
    {
        $trim = trim(?, ' ');

        return array_values(array_map($trim, $names));
    }
}
