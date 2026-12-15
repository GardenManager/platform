<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Fixture\Outbox;

use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class EmitScopedEventCommandHandler
{
    public const string CELL_TYPE = 'identity.organization.created.v1';

    public function __construct(private OutboxEmitter $outbox) {}

    public function __invoke(EmitScopedEventCommand $command): void
    {
        if (null === $command->tenantId) {
            $this->outbox->emitWithoutTenant(self::CELL_TYPE, $command->aggregateId, 1, ['personal' => false]);

            return;
        }
        $this->outbox->emitIn($command->tenantId, 'audit.sample.recorded.v1', $command->aggregateId, 1, ['resourceId' => $command->aggregateId->toBase32()]);
    }
}
