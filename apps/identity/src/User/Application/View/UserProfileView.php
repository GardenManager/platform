<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\View;

use Symfony\Component\Uid\Uuid;

/**
 * A user by the name and the email the provider last asserted, each null when it asserted none.
 */
final readonly class UserProfileView
{
    public function __construct(
        public Uuid $principalId,
        public ?string $displayName,
        public ?string $email,
    ) {}
}
