<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Example\Application\Command;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

#[RequiresPermission('can_manage_examples')]
final readonly class CreateExampleCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $exampleId,
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        public string $name,
    ) {}
}
