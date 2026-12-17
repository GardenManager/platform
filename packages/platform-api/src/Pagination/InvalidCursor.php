<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Pagination;

use GardenManager\Platform\Api\Exception\ProblemException;

/**
 * The cursor of a list is not one that the list gave.
 */
final class InvalidCursor extends ProblemException
{
    private const int LOGGED_LENGTH = 64;

    public static function of(string $cursor): self
    {
        return new self(
            'The cursor is not one that this list gave; start again from the first page.',
            ['cursor' => mb_substr($cursor, 0, self::LOGGED_LENGTH)],
        );
    }

    public function type(): string
    {
        return 'cursor-invalid';
    }

    public function title(): string
    {
        return 'Invalid cursor';
    }

    public function status(): int
    {
        return 400;
    }
}
