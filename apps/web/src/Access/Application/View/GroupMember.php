<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

/**
 * A member of a group and who keeps them in it: `manual` for whoever manages the groups, or `claim` for the group
 * claim of their access token, which puts them into it at each login.
 */
final readonly class GroupMember
{
    public const string BY_CLAIM = 'claim';

    public function __construct(
        public Member $person,
        public string $origin,
    ) {}
}
