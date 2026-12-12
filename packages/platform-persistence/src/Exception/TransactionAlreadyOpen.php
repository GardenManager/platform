<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Exception;

use LogicException;

/**
 * A tenant transaction began where one is open already: its settings would be those of the open one.
 */
final class TransactionAlreadyOpen extends LogicException
{
    public static function onTheTenantConnection(): self
    {
        return new self('A transaction is already open on the tenant connection; a tenant transaction begins only outside one.');
    }
}
