<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Exception;

use RuntimeException;
use Throwable;

/**
 * A call to a service API that did not succeed. The message names the method and the URL and never a token.
 */
abstract class ApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $method,
        public readonly string $url,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
