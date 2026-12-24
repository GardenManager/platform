<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use GardenManager\Platform\Cqrs\Authorization\Principal;

/**
 * A service asked for what only a user has, such as a user record or a membership.
 */
final class NotAUser extends ProblemException
{
    public static function principal(Principal $principal): self
    {
        return new self(sprintf('%s is not a user.', $principal), ['principal' => (string) $principal]);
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
