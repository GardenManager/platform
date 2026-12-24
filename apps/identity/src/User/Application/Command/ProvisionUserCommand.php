<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Creates the user record of the principal on first use and caches the display name and email its access token
 * asserts; web has it sent after each login and each refresh of the tokens.
 */
#[NoPermissionRequired(reason: 'A user provisions only their own record, which the principal of the access token names.')]
final readonly class ProvisionUserCommand implements Command
{
    public function __construct(
        public Principal $principal,
        #[Assert\Length(max: 255)]
        public ?string $displayName,
        #[Assert\Length(max: 320)]
        public ?string $email,
    ) {}
}
