<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Status;

/**
 * The lifecycle status of a tenant, as TenantStatusGate reads it. Only an active tenant takes requests.
 */
enum TenantStatus: string
{
    case Provisioning = 'provisioning';
    case Failed = 'failed';
    case Active = 'active';
    case Suspended = 'suspended';
    case Deleting = 'deleting';
}
