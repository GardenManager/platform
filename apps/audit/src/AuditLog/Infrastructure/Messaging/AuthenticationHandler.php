<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Messaging;

use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Platform\Messaging\Consumer\AsEventHandler;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\EventHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Records each login and logout of the audit topic in the audit log of the cell, as the audit service: the user is the
 * resource, and there are no values.
 */
#[AsEventHandler(self::CELL_TYPE)]
final readonly class AuthenticationHandler implements EventHandler
{
    public const string CELL_TYPE = 'audit.cell-authentication.recorded.v1';
    private const string USER = 'identity.user';

    public function __construct(
        private AuditEventEntries $entries,
    ) {}

    public function handle(ConsumedEvent $event): void
    {
        $this->entries->record(
            $event,
            match ($action = AuditEventEntries::text($event, $event->data, 'action')) {
                'login' => AuditAction::Login,
                'logout' => AuditAction::Logout,
                default => throw AuditEventEntries::unprocessable($event, sprintf('its action %s is unknown', $action)),
            },
            self::USER,
            Uuid::fromString(AuditEventEntries::text($event, $event->data, 'userId')),
            [],
            [],
        );
    }
}
