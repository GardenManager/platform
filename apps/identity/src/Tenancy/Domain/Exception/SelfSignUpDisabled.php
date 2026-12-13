<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;

/**
 * The cell is invite-only, so signing up creates nothing.
 */
final class SelfSignUpDisabled extends ProblemException
{
    public static function inviteOnly(): self
    {
        return new self('This installation is invite-only; ask for an invitation to a tenant.');
    }

    public function type(): string
    {
        return 'self-signup-disabled';
    }

    public function title(): string
    {
        return 'Self sign-up disabled';
    }

    public function status(): int
    {
        return 403;
    }
}
