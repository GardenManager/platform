<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\User\Application\View\UserProfileView;
use Symfony\Component\Uid\Uuid;

/**
 * A member of a tenant, by the principal id, with the name and the email of the user record and the role of the
 * membership.
 */
final readonly class TenantMemberView
{
    public function __construct(
        public Uuid $userId,
        public ?string $displayName,
        public ?string $email,
        public string $role,
    ) {}

    public static function of(Membership $membership, UserProfileView $profile): self
    {
        return new self($membership->userId(), $profile->displayName, $profile->email, $membership->role()->value);
    }
}
