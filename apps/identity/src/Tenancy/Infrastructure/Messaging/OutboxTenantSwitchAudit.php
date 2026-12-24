<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Identity\Tenancy\Application\TenantSwitchAudit;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Emits audit.authentication.recorded.v1 through the outbox of identity, each event an aggregate of its own.
 */
final readonly class OutboxTenantSwitchAudit implements TenantSwitchAudit
{
    public const string TYPE = 'audit.authentication.recorded.v1';
    private const int VERSION = 1;

    public function __construct(private OutboxEmitter $outbox) {}

    public function entered(Ulid $tenantId, Uuid $userId): void
    {
        $this->outbox->emitIn($tenantId, self::TYPE, new Ulid(), self::VERSION, ['action' => 'tenant-switch', 'userId' => $userId->toRfc4122()]);
    }
}
