<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RecordProbeCommandHandler
{
    public function __construct(private OutboxEmitter $outbox) {}

    public function __invoke(RecordProbeCommand $command): void
    {
        $this->outbox->emit(ProbeCommandHandler::EVENT, $command->probeId, 2, ['resourceId' => $command->probeId->toBase32()]);
    }
}
