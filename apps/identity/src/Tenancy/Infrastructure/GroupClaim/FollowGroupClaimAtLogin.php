<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\GroupClaim;

use GardenManager\Identity\User\Application\Dto\UserSignedIn;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final readonly class FollowGroupClaimAtLogin
{
    public function __construct(
        private ClaimedGroups $groups,
    ) {}

    public function __invoke(UserSignedIn $event): void
    {
        $this->groups->followAfterCommit($event->principal);
    }
}
