<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Exception;

use LogicException;

/**
 * A statement on the tenant connection outside a transaction, which never reaches the database.
 */
final class StatementOutsideTransaction extends LogicException
{
    private const int SQL_LENGTH = 120;

    public static function refused(string $sql): self
    {
        $sql = trim((string) preg_replace('/\s+/', ' ', $sql));
        if (mb_strlen($sql) > self::SQL_LENGTH) {
            $sql = mb_substr($sql, 0, self::SQL_LENGTH) . '…';
        }

        return new self(sprintf(
            'The tenant connection refuses "%s" outside a transaction; run it inside a request or in TenantTransaction::run().',
            $sql,
        ));
    }
}
