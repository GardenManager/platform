<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use DateTimeImmutable;
use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use GardenManager\Platform\Temporal\Workflow\WorkflowPayload;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV5;

/**
 * One property of each type that a payload may hold.
 */
#[WorkflowPayload]
final readonly class RecordedPayload
{
    public function __construct(
        public Ulid $tenantId,
        public UuidV5 $userId,
        public TenantStatus $status,
        public int $count,
        public bool $done,
        public DateTimeImmutable $at,
        public ?Ulid $next = null,
    ) {}
}
