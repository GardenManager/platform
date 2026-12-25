<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use GardenManager\Platform\Cqrs\Attribute\NoPermissionRequired;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use Symfony\Component\Uid\Ulid;

/**
 * Writes version 1 of the probe as an event and asks for its workflow.
 */
#[NoPermissionRequired(reason: 'A fixture that no request reaches.')]
final readonly class ProbeCommand implements Command
{
    /**
     * @param int  $starts how often the handler asks for the workflow, with the same id
     * @param bool $fail   whether the handler throws afterwards
     * @param bool $event  whether the handler writes the event
     */
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $probeId,
        public int $starts = 1,
        public bool $fail = false,
        public bool $event = true,
    ) {}
}
