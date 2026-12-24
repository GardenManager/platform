<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Messaging;

use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Records each login and logout of the audit topic in the audit log of the cell, whose resource is the user, and each
 * switch of the tenant in the log of the tenant entered, whose resource is that tenant, as the audit service. There are
 * no values.
 */
#[AsEventHandler(self::TYPE)]
#[AsEventHandler(self::CELL_TYPE)]
final readonly class AuthenticationHandler implements EventHandler
{
    public const string TYPE = 'audit.authentication.recorded.v1';
    public const string CELL_TYPE = 'audit.cell-authentication.recorded.v1';
    private const string USER = 'identity.user';
    private const string TENANT = 'identity.tenant';

    public function __construct(
        private AuditEventEntries $entries,
    ) {}

    public function handle(ConsumedEvent $event): void
    {
        $action = match ($name = AuditEventEntries::text($event, $event->data, 'action')) {
            'login' => AuditAction::Login,
            'logout' => AuditAction::Logout,
            'tenant-switch' => AuditAction::TenantSwitch,
            default => throw AuditEventEntries::unprocessable($event, sprintf('its action %s is unknown', $name)),
        };
        [$resourceType, $resourceId] = null === $event->tenantId
            ? [self::USER, Uuid::fromString(AuditEventEntries::text($event, $event->data, 'userId'))]
            : [self::TENANT, Uuid::fromString($event->tenantId->toRfc4122())];

        $this->entries->record($event, $action, $resourceType, $resourceId, [], []);
    }
}
