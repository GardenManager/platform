<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\Message;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

#[RequiresPermission('can_record_probe')]
final readonly class RecordProbeCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        #[Assert\NotBlank]
        public string $note,
        public bool $fail = false,
    ) {}
}
