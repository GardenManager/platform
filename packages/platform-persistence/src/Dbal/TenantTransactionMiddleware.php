<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Dbal;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use GardenManager\Platform\Persistence\TransactionSetting;

/**
 * The middleware of the tenant connection: right after every BEGIN it makes the transaction-local settings, such as
 * app.tenant_id, and it refuses every statement outside a transaction before it reaches the database.
 */
final readonly class TenantTransactionMiddleware implements Middleware
{
    /**
     * @param iterable<TransactionSetting> $settings
     */
    public function __construct(
        private iterable $settings,
        private TransactionGuard $guard,
    ) {}

    public function wrap(Driver $driver): Driver
    {
        return new TenantTransactionDriver($driver, $this->settings, $this->guard);
    }
}
