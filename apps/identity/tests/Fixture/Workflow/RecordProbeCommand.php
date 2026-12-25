<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * The step of the probe workflow: writes version 2 of the probe as an event.
 */
#[NoPermissionRequired(reason: 'A fixture that no request reaches.')]
final readonly class RecordProbeCommand implements Command
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $probeId,
    ) {}
}
