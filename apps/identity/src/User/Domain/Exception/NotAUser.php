<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;

/**
 * Only a user principal has a user record; a service principal asked for one.
 */
final class NotAUser extends ProblemException
{
    public static function principal(string $principal): self
    {
        return new self(sprintf('%s is not a user and has no user record.', $principal), ['principal' => $principal]);
    }

    public function type(): string
    {
        return 'not-a-user';
    }

    public function title(): string
    {
        return 'Not a user';
    }

    public function status(): int
    {
        return 403;
    }
}
