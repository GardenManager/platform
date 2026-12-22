<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\View;

use Symfony\Component\Uid\Uuid;

/**
 * A user by the name others see, without the email.
 */
final readonly class UserNameView
{
    public function __construct(
        public Uuid $principalId,
        public ?string $displayName,
    ) {}
}
