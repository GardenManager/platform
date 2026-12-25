<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Platform\Audit\AuditEmitter;
use LogicException;
use Symfony\Component\Uid\Ulid;

/**
 * Records an audited entity whose row a repository inserted or deleted without the entity manager, with the fields, masks and
 * exclusions that its attributes declare, as the listener records a flush.
 */
final readonly class EntityAudit
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AuditEmitter $audit,
    ) {}

    public function created(object $entity): Ulid
    {
        $audited = AuditedEntity::of($this->entityManager, $entity)
            ?? throw new LogicException(sprintf('%s is not audited.', $entity::class));

        return $this->audit->created($audited->tenantId($entity), $audited->resourceType, $audited->resourceId($entity), $audited->current($entity));
    }

    public function deleted(object $entity): Ulid
    {
        $audited = AuditedEntity::of($this->entityManager, $entity)
            ?? throw new LogicException(sprintf('%s is not audited.', $entity::class));

        return $this->audit->deleted($audited->tenantId($entity), $audited->resourceType, $audited->resourceId($entity), $audited->current($entity));
    }
}
