<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture;

use GardenManager\Platform\Tenancy\Membership\TenantMembership;
use Symfony\Component\Uid\Ulid;

/**
 * Admits the principal of every request to every tenant but those a test refuses, and records the tenants it was asked
 * about.
 */
final class FixedTenantMembership implements TenantMembership
{
    /**
     * @var array<string, true>
     */
    private array $refused = [];

    /**
     * @var list<string>
     */
    public array $asked = [];

    public function refuse(Ulid $tenantId): void
    {
        $this->refused[$tenantId->toString()] = true;
    }

    public function admits(Ulid $tenantId): bool
    {
        $this->asked[] = $tenantId->toString();

        return !isset($this->refused[$tenantId->toString()]);
    }

    public function permission(): string
    {
        return 'can_view_tenant';
    }
}
