<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Application\Query;

use GardenManager\Web\Tenancy\Application\View\MyTenant;
use LogicException;

/**
 * The tenant of a tenant page: one of the user's tenants and active, as checked before the controller runs.
 */
interface CurrentTenant
{
    /**
     * @throws LogicException outside a tenant page
     */
    public function get(): MyTenant;
}
