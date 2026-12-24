<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Read;

use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Ulid;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RecordSensitiveReadCommandHandler
{
    public function __construct(private OutboxEmitter $outbox) {}

    public function __invoke(RecordSensitiveReadCommand $command): void
    {
        null === $command->tenantId
            ? $this->outbox->emitWithoutTenant(AuditedRead::CELL_TYPE, new Ulid(), AuditedRead::VERSION, $command->read->data())
            : $this->outbox->emitIn($command->tenantId, AuditedRead::TYPE, new Ulid(), AuditedRead::VERSION, $command->read->data());
    }
}
