<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\View;

use Symfony\Component\Uid\Uuid;

/**
 * A user who has a user record, by the principal id alone.
 */
final readonly class UserReferenceView
{
    public function __construct(
        public Uuid $principalId,
    ) {}
}
