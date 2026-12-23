<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application\Command;

use GardenManager\Identity\Tenancy\Domain\Entity\Group;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Gives a group another name and description, each kept when it is null.
 */
#[RequiresPermission('can_manage_groups', accessChange: true)]
final readonly class ChangeGroupCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $groupId,
        public int $expectedVersion,
        #[Assert\Sequentially([new Assert\NotBlank(allowNull: true, normalizer: 'trim'), new Assert\Length(max: Group::MAX_NAME_LENGTH), new Assert\Regex(Group::NAME)])]
        public ?string $name,
        #[Assert\Sequentially([new Assert\Length(max: Group::MAX_DESCRIPTION_LENGTH), new Assert\Regex(Group::DESCRIPTION)])]
        public ?string $description,
    ) {}
}
