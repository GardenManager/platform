<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use GardenManager\Identity\Tenancy\Domain\Entity\GroupMember;
use GardenManager\Identity\Tenancy\Domain\Enum\GroupMemberOrigin;
use GardenManager\Identity\User\Application\View\UserProfileView;
use Symfony\Component\Uid\Uuid;

/**
 * A user in a group, by the principal id, with the name and the email of the user record and who keeps them there.
 */
final readonly class GroupMemberView
{
    public function __construct(
        public Uuid $userId,
        public ?string $displayName,
        public ?string $email,
        public GroupMemberOrigin $origin,
    ) {}

    public static function of(GroupMember $member, UserProfileView $profile): self
    {
        return new self($member->userId(), $profile->displayName, $profile->email, $member->origin());
    }
}
