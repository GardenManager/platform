<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;

/**
 * The cell lets nobody create an organization of their own: it is invite-only.
 */
final class OrganizationCreationNotAllowed extends ProblemException
{
    public static function inviteOnly(): self
    {
        return new self('This installation is invite-only; an organization is created by an operator or through an invitation.');
    }

    public function type(): string
    {
        return 'organization-creation-not-allowed';
    }

    public function title(): string
    {
        return 'Organization creation not allowed';
    }

    public function status(): int
    {
        return 403;
    }
}
