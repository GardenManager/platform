<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Application\View;

use Symfony\Component\Uid\Ulid;

/**
 * A tenant in which the signed-in user has a membership, as identity lists it.
 */
final readonly class MyTenant
{
    public const string ACTIVE = 'active';

    /**
     * @param string $status provisioning, active, suspended or deleting
     */
    public function __construct(
        public Ulid $id,
        public string $name,
        public string $status,
    ) {}

    /**
     * Whether its pages can be opened: the APIs refuse a tenant in any other status.
     */
    public function isActive(): bool
    {
        return self::ACTIVE === $this->status;
    }
}
