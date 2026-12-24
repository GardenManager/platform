<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Fixture\Outbox;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

#[NoPermissionRequired(reason: 'A fixture of the outbox tests, which require no permission of the model.')]
final readonly class WriteSampleCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $id,
        public bool $fail = false,
        public bool $invalid = false,
        public bool $replaceTransaction = false,
        public bool $nested = false,
        public bool $details = false,
        public bool $repeat = false,
        public ?string $reason = null,
    ) {}
}
