<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Policy;

use GardenManager\Identity\Tenancy\Domain\Exception\EmailNotVerified;
use GardenManager\Identity\Tenancy\Domain\Exception\OrganizationCreationNotAllowed;
use GardenManager\Identity\Tenancy\Domain\Exception\SelfSignUpDisabled;

/**
 * Who may create an organization in this cell. With self sign-up on, as in a pooled cell, any principal whose email
 * the identity provider verified; with it off, as in a dedicated cell, nobody yet: cell operators and invitations
 * come later.
 */
final readonly class SignUpPolicy
{
    public function __construct(
        private bool $selfSignUp,
    ) {}

    /**
     * @throws SelfSignUpDisabled when the cell is invite-only
     * @throws EmailNotVerified
     */
    public function assertMaySignUp(bool $emailVerified): void
    {
        if (!$this->selfSignUp) {
            throw SelfSignUpDisabled::inviteOnly();
        }
        if (!$emailVerified) {
            throw EmailNotVerified::forSignUp();
        }
    }

    /**
     * @throws OrganizationCreationNotAllowed when the cell is invite-only
     * @throws EmailNotVerified
     */
    public function assertMayCreateOrganization(bool $emailVerified): void
    {
        if (!$this->selfSignUp) {
            throw OrganizationCreationNotAllowed::inviteOnly();
        }
        if (!$emailVerified) {
            throw EmailNotVerified::forOrganization();
        }
    }
}
