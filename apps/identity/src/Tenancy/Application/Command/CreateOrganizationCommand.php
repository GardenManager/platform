<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use DateTimeImmutable;
use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Creates an organization without a tenant at $createdAt. $emailVerified is what the access token of the principal asserts.
 */
#[NoPermissionRequired(reason: 'No organization exists to hold a permission yet; the handler applies the sign-up policy of the cell.')]
final readonly class CreateOrganizationCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $organizationId,
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $name,
        public bool $emailVerified,
        public DateTimeImmutable $createdAt,
    ) {}
}
