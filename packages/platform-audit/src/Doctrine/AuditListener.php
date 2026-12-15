<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Doctrine;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use GardenManager\Platform\Audit\Action;
use GardenManager\Platform\Audit\AuditEmitter;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Reads the creations, changes and deletions of audited entities when a flush begins and records them as audit events
 * once it has written them, in the transaction of the command whose flush it is. A flush that fails records nothing,
 * and a flush outside a command that changes an audited entity fails, as the outbox requires a command.
 */
final class AuditListener implements ResetInterface
{
    /** @var list<PendingChange> */
    private array $pending = [];

    public function __construct(private readonly AuditEmitter $audit) {}

    public function onFlush(OnFlushEventArgs $event): void
    {
        $this->pending = [];
        $entityManager = $event->getObjectManager();
        $unitOfWork = $entityManager->getUnitOfWork();

        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            $audited = AuditedEntity::of($entityManager, $entity);
            if (null !== $audited) {
                $this->pending[] = new PendingChange(Action::Create, $audited->tenantId($entity), $audited->resourceType, $audited->resourceId($entity), [], $audited->current($entity));
            }
        }
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            $audited = AuditedEntity::of($entityManager, $entity);
            if (null === $audited) {
                continue;
            }
            [$before, $after] = $audited->changes($unitOfWork->getEntityChangeSet($entity));
            if ([] !== $after) {
                $this->pending[] = new PendingChange(Action::Update, $audited->tenantId($entity), $audited->resourceType, $audited->resourceId($entity), $before, $after);
            }
        }
        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            $audited = AuditedEntity::of($entityManager, $entity);
            if (null !== $audited) {
                $this->pending[] = new PendingChange(Action::Delete, $audited->tenantId($entity), $audited->resourceType, $audited->resourceId($entity), $audited->original($unitOfWork->getOriginalEntityData($entity)), []);
            }
        }
    }

    public function postFlush(PostFlushEventArgs $event): void
    {
        [$pending, $this->pending] = [$this->pending, []];
        foreach ($pending as $change) {
            $change->record($this->audit);
        }
    }

    public function reset(): void
    {
        $this->pending = [];
    }
}
