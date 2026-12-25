<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use GardenManager\Platform\Temporal\Start\WorkflowStarts;
use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ProbeCommandHandler
{
    public const string EVENT = 'audit.sample.recorded.v1';

    public function __construct(
        private OutboxEmitter $outbox,
        private WorkflowStarts $workflows,
    ) {}

    public function __invoke(ProbeCommand $command): void
    {
        if ($command->event) {
            $this->outbox->emitIn($command->tenantId, self::EVENT, $command->probeId, 1, ['resourceId' => $command->probeId->toBase32()]);
        }
        for ($i = 0; $i < $command->starts; ++$i) {
            $this->workflows->enqueue($command->tenantId, 'start-probe', 'start-probe/' . $command->probeId, $command->tenantId, $command->probeId);
        }
        if ($command->fail) {
            throw new RuntimeException('The handler fails on request.');
        }
    }
}
