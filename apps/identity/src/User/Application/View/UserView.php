<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\View;

use Symfony\Component\Uid\Uuid;

final readonly class UserView
{
    public function __construct(
        public Uuid $principalId,
        public ?string $displayName,
        public ?string $email,
    ) {}
}
