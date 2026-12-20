<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Exception;

/**
 * OpenFGA refused the request itself, which the same request would meet again: an invalid tuple, a relation the
 * model does not define, an unknown store or model, too many tuples, and so on. A Write refused this way wrote nothing.
 */
final class OpenFgaRequestRefused extends OpenFgaException
{
    /**
     * @param string $errorCode the code of the OpenFGA error, such as `validation_error`
     */
    public function __construct(
        string $operation,
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
    ) {
        parent::__construct(sprintf('The OpenFGA %s was refused with %d %s: %s', $operation, $status, $errorCode, $message), $operation);
    }
}
