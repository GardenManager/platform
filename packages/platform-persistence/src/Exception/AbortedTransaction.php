<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Exception;

use LogicException;

/**
 * The commit of a transaction in which a statement failed outside a savepoint, which PostgreSQL would turn into a
 * silent rollback. The transaction is rolled back instead.
 */
final class AbortedTransaction extends LogicException
{
    public static function atCommit(): self
    {
        return new self('A statement of the tenant transaction failed outside a savepoint, so it was rolled back instead of committed; catch the failure of a statement only inside transactional().');
    }
}
