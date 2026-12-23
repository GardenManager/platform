<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Table;

use LogicException;
use Symfony\Component\Uid\Ulid;

/**
 * The ids that a page gives a table of the Access module as its parameters.
 */
final class Parameters
{
    /**
     * @param array<string, string> $parameters
     */
    public static function ulid(array $parameters, string $name): Ulid
    {
        $value = $parameters[$name] ?? '';

        return Ulid::isValid($value, \Symfony\Component\Uid\Ulid::FORMAT_BASE_32)
            ? Ulid::fromString($value)
            : throw new LogicException(sprintf('The table needs a ULID as the parameter %s.', $name));
    }
}
