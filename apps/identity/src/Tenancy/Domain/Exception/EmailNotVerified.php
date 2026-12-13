<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;

/**
 * Self sign-up and the creation of an organization need an email address that the identity provider verified.
 */
final class EmailNotVerified extends ProblemException
{
    public static function forSignUp(): self
    {
        return new self('Signing up needs an email address that the identity provider verified; verify it there and try again.');
    }

    public static function forOrganization(): self
    {
        return new self('Creating an organization needs an email address that the identity provider verified; verify it there and try again.');
    }

    public function type(): string
    {
        return 'email-not-verified';
    }

    public function title(): string
    {
        return 'Email not verified';
    }

    public function status(): int
    {
        return 403;
    }
}
