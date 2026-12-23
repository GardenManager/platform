<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\View;

use GardenManager\Identity\User\Application\View\UserProfileView;

/**
 * An invitation of a list with the user who created it.
 */
final readonly class ListedInvitationView
{
    public function __construct(
        public InvitationView $invitation,
        public UserProfileView $inviter,
    ) {}
}
