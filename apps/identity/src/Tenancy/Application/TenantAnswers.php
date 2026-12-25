<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Application;

use Symfony\Component\Uid\Ulid;

/**
 * The answers to requests that were recorded for their repetition, which may name a tenant and hold its data.
 */
interface TenantAnswers
{
    /**
     * Forgets every answer to a request inside the tenant, and its key. It runs inside the tenant.
     */
    public function forgetOf(Ulid $tenantId): void;

    /**
     * Forgets the answer to the request that created the tenant, and its key. It runs outside every tenant.
     */
    public function forgetCreationOf(Ulid $tenantId): void;
}
