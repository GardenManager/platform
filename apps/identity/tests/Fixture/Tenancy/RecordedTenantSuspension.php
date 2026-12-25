<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Application\TenantSuspension;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use Symfony\Component\Uid\Uuid;

/**
 * The runs that a handler asked for, each as its kind, its id and the user it works for.
 */
final class RecordedTenantSuspension implements TenantSuspension
{
    /** @var list<array{string, string, string}> */
    private array $recorded = [];

    public function suspend(Tenant $tenant, Uuid $userId): void
    {
        $this->recorded[] = ['suspend', (string) $tenant->workflowRun(), $userId->toRfc4122()];
    }

    public function resume(Tenant $tenant, Uuid $userId): void
    {
        $this->recorded[] = ['resume', (string) $tenant->workflowRun(), $userId->toRfc4122()];
    }

    /**
     * @return list<array{string, string, string}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }
}
