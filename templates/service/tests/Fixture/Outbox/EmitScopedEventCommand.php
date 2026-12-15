<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Fixture\Outbox;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Emits a sample of the tenant $tenantId by naming it, or a fact of the cell when $tenantId is null.
 */
#[NoPermissionRequired(reason: 'A fixture of the outbox tests, which also runs outside every tenant.')]
final readonly class EmitScopedEventCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public ?Ulid $tenantId,
        public Ulid $aggregateId,
    ) {}
}
