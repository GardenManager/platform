<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Doctrine;

use GardenManager\Platform\Audit\Action;
use GardenManager\Platform\Audit\AuditEmitter;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\Ulid;

/**
 * A change of an audited entity that a flush is writing, recorded once it has.
 */
final readonly class PendingChange
{
    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function __construct(
        private Action $action,
        private ?Ulid $tenantId,
        private string $resourceType,
        private AbstractUid $resourceId,
        private array $before,
        private array $after,
    ) {}

    public function record(AuditEmitter $audit): void
    {
        match ($this->action) {
            Action::Create => $audit->created($this->tenantId, $this->resourceType, $this->resourceId, $this->after),
            Action::Update => $audit->updated($this->tenantId, $this->resourceType, $this->resourceId, $this->before, $this->after),
            Action::Delete => $audit->deleted($this->tenantId, $this->resourceType, $this->resourceId, $this->before),
        };
    }
}
