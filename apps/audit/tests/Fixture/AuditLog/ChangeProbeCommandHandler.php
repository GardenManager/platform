<?php

declare(strict_types=1);

namespace GardenManager\Audit\Tests\Fixture\AuditLog;

use GardenManager\Platform\Audit\AuditEmitter;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ChangeProbeCommandHandler
{
    public const string RESOURCE = 'audit.probe';

    public function __construct(
        private AuditEmitter $audit,
    ) {}

    public function __invoke(ChangeProbeCommand $command): void
    {
        $this->audit->updated($command->tenantId, self::RESOURCE, $command->id, ['status' => 'active'], ['status' => 'suspended']);
    }
}
