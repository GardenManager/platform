<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Creates the personal organization of the principal and its tenant, under the ids given, unless the principal has a
 * personal organization already. $name and $emailVerified are what the access token of the principal asserts; a
 * verified email gives a name.
 */
#[NoPermissionRequired(reason: 'A principal signs up only itself, which the principal of the message names; the handler applies the sign-up policy of the cell.')]
final readonly class SignUpCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $organizationId,
        public Ulid $tenantId,
        #[Assert\Length(max: 255)]
        public string $name,
        public bool $emailVerified,
    ) {}
}
