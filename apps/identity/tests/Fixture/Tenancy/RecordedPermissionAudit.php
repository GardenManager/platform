<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Application\PermissionAudit;
use GardenManager\Identity\Tenancy\Domain\Entity\Membership;
use GardenManager\Identity\Tenancy\Infrastructure\Authorization\TenancyTuples;

/**
 * The permissions a handler recorded as granted or revoked, each as the tuple of its membership.
 */
final class RecordedPermissionAudit implements PermissionAudit
{
    /** @var list<array{string, string}> */
    private array $recorded = [];

    public function granted(Membership $membership): void
    {
        $this->recorded[] = ['grant', TenancyTuples::of($membership)->toString()];
    }

    public function revoked(Membership $membership): void
    {
        $this->recorded[] = ['revoke', TenancyTuples::of($membership)->toString()];
    }

    /**
     * @return list<array{string, string}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }
}
