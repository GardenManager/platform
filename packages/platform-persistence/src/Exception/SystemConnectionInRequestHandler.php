<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Exception;

use LogicException;

final class SystemConnectionInRequestHandler extends LogicException
{
    /**
     * @param string       $handler such as 'The request handler "App\Http\ReportProcessor"'
     * @param list<string> $path    the services from the handler to the system connection
     */
    public static function reachedFrom(string $handler, array $path): self
    {
        return new self(sprintf(
            '%s reaches the system connection, which bypasses row-level security and is reserved for cross-tenant jobs: %s.',
            $handler,
            implode(' -> ', $path),
        ));
    }
}
