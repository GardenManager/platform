<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Access;

use GardenManager\Platform\Audit\AccessAuditEmitter;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class RecordDeniedAccessCommandHandler
{
    public function __construct(private AccessAuditEmitter $audit) {}

    public function __invoke(RecordDeniedAccessCommand $command): void
    {
        $this->audit->denied($command->tenantId, $command->permission, $command->object, $command->deniedBy, $command->route, $command->messageClass);
    }
}
