<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Messaging;

use GardenManager\Identity\Tenancy\Application\Command\SyncCellAccessCommand;
use GardenManager\Identity\Tenancy\Application\Command\SyncGroupAccessCommand;
use GardenManager\Identity\Tenancy\Application\Command\SyncOrganizationAccessCommand;
use GardenManager\Identity\Tenancy\Application\Command\SyncRoleAccessCommand;
use GardenManager\Identity\Tenancy\Application\Command\SyncTenantAccessCommand;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\UnprocessableEvent;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Turns a fact of the Tenancy module into the sync of the authorization tuples of its tenant, role, group, organization or cell, as
 * the identity service. An OpenFGA that does not answer is a transient failure, which the consumer retries for as long as
 * it takes.
 */
final readonly class AccessProjector
{
    public const string SERVICE = 'identity';

    public function __construct(
        private CommandBus $commands,
    ) {}

    public function syncTenantOf(ConsumedEvent $event): void
    {
        $this->dispatch(new SyncTenantAccessCommand(Principal::service(self::SERVICE), self::tenantOf($event)));
    }

    /**
     * Syncs the role that the event is about, and its tenant, whose tuples hold the permissions of the role.
     */
    public function syncRoleOf(ConsumedEvent $event): void
    {
        $this->syncTenantOf($event);
        $this->dispatch(new SyncRoleAccessCommand(Principal::service(self::SERVICE), self::tenantOf($event), $event->aggregateId));
    }

    /**
     * Syncs the role that the data of the event names in roleId.
     */
    public function syncAssignedRoleOf(ConsumedEvent $event): void
    {
        $this->dispatch(new SyncRoleAccessCommand(Principal::service(self::SERVICE), self::tenantOf($event), self::idOf($event, 'roleId', 'role')));
    }

    public function syncGroupOf(ConsumedEvent $event): void
    {
        $this->dispatch(new SyncGroupAccessCommand(Principal::service(self::SERVICE), self::tenantOf($event), $event->aggregateId));
    }

    public function syncOrganization(Ulid $organizationId): void
    {
        $this->dispatch(new SyncOrganizationAccessCommand(Principal::service(self::SERVICE), $organizationId));
    }

    /**
     * Syncs the organization that the data of the event names in organizationId.
     */
    public function syncOrganizationOf(ConsumedEvent $event): void
    {
        $this->syncOrganization(self::idOf($event, 'organizationId', 'organization'));
    }

    /**
     * Syncs the cell that the data of the event names in cellId.
     */
    public function syncCellOf(ConsumedEvent $event): void
    {
        $id = $event->data->cellId ?? null;
        if (!is_string($id) || !Uuid::isValid($id, Uuid::FORMAT_RFC_4122)) {
            throw new UnprocessableEvent(sprintf('The event %s of the type "%s" names no cell.', $event->id, $event->type));
        }
        $this->dispatch(new SyncCellAccessCommand(Principal::service(self::SERVICE), Uuid::fromString($id)));
    }

    private static function idOf(ConsumedEvent $event, string $field, string $what): Ulid
    {
        $id = $event->data->{$field} ?? null;
        if (!is_string($id) || !Ulid::isValid($id, Ulid::FORMAT_BASE_32)) {
            throw new UnprocessableEvent(sprintf('The event %s of the type "%s" names no %s.', $event->id, $event->type, $what));
        }

        return Ulid::fromString($id);
    }

    private static function tenantOf(ConsumedEvent $event): Ulid
    {
        return $event->tenantId ?? throw new UnprocessableEvent(sprintf('The event %s of the type "%s" names no tenant.', $event->id, $event->type));
    }

    private function dispatch(SyncTenantAccessCommand|SyncRoleAccessCommand|SyncGroupAccessCommand|SyncOrganizationAccessCommand|SyncCellAccessCommand $command): void
    {
        try {
            $this->commands->dispatch($command);
        } catch (OpenFgaUnavailable $unavailable) {
            throw new AuthorizationStoreUnavailable($unavailable);
        }
    }
}
