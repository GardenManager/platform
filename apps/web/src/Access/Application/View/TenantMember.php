<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Application\View;

/**
 * A member of a tenant with the role of the membership, `owner` or `member`.
 */
final readonly class TenantMember
{
    public function __construct(
        public Member $person,
        public string $membership,
    ) {}
}
