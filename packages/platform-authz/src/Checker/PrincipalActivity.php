<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Checker;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use Symfony\Component\Uid\Ulid;

/**
 * The store of what the checker knows of each principal across requests, workers and services.
 */
interface PrincipalActivity
{
    /**
     * @throws PrincipalActivityUnavailable
     */
    public function read(Principal $principal): PrincipalActivityState;

    /**
     * @throws PrincipalActivityUnavailable
     */
    public function enterTenant(Principal $principal, Ulid $tenant): void;

    /**
     * @param float $until the end of the window of the write, in Unix time
     *
     * @throws PrincipalActivityUnavailable
     */
    public function recordWrite(Principal $principal, float $until): void;
}
