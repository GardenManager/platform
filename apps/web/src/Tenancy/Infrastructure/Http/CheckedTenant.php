<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use GardenManager\Web\Tenancy\Application\View\MyTenant;
use LogicException;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The tenant of the request that TenantAccessGate let in; empty before the gate and after the request.
 */
final class CheckedTenant implements CurrentTenant, ResetInterface
{
    private ?MyTenant $tenant = null;

    public function get(): MyTenant
    {
        return $this->tenant ?? throw new LogicException('The request is in no tenant that TenantAccessGate let in.');
    }

    public function enter(MyTenant $tenant): void
    {
        $this->tenant = $tenant;
    }

    public function reset(): void
    {
        $this->tenant = null;
    }
}
