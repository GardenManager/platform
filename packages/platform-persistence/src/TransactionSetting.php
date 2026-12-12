<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence;

/**
 * A transaction-local setting of the tenant connection, such as app.tenant_id, which TenantTransactionMiddleware
 * makes right after every BEGIN. A service implementing it is collected by autoconfiguration.
 */
interface TransactionSetting
{
    /**
     * The name of the setting, with a prefix such as app.
     */
    public function name(): string;

    /**
     * The value for the transaction that begins: '' where there is none, which a row-level security policy reads as no match.
     */
    public function value(): string;
}
