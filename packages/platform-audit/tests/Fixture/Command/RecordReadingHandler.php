<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Command;

use GardenManager\Platform\Audit\AuditEmitter;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RecordReadingHandler
{
    public function __construct(private AuditEmitter $audit) {}

    public function __invoke(RecordReading $command): void
    {
        $this->audit->updated($command->tenantId, 'garden.sensor', $command->sensorId, ['reading' => $command->before], ['reading' => $command->after]);
    }
}
