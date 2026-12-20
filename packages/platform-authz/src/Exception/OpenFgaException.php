<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Exception;

use RuntimeException;
use Throwable;

/**
 * A call to OpenFGA that brought no answer to use; a check that ends in one is a denial.
 */
abstract class OpenFgaException extends RuntimeException
{
    /**
     * @param string $operation the API operation, such as `Check` or `Write`
     */
    public function __construct(
        string $message,
        public readonly string $operation,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
