<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\OpenApi;

use GardenManager\Platform\Api\OpenApi\ApiOperation;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Message\Query;
use LogicException;
use ReflectionClass;

/**
 * The commands and queries that the provider and the processor of an operation dispatch: those they import.
 */
final readonly class OperationMessages
{
    private const string IMPORT = '/^use ([A-Za-z0-9_\\\\]+)(?: as \\w+)?;$/m';

    /**
     * @return list<class-string<Command>|class-string<Query<mixed>>>
     *
     * @throws LogicException when the operation has a provider or processor and none of them imports a message
     */
    public function of(ApiOperation $operation): array
    {
        $messages = [];
        foreach ($operation->handlers as $handler) {
            $file = new ReflectionClass($handler)->getFileName();
            preg_match_all(self::IMPORT, false === $file ? '' : (string) file_get_contents($file), $imports);
            foreach ($imports[1] as $class) {
                if (is_subclass_of($class, Command::class) || is_subclass_of($class, Query::class)) {
                    $messages[] = $class;
                }
            }
        }
        if ([] === $messages && [] !== $operation->handlers) {
            throw new LogicException(sprintf('The operation "%s" dispatches no command and no query: %s imports none.', $operation->route, implode(' or ', $operation->handlers)));
        }

        return $messages;
    }

    public function requirePermission(ApiOperation $operation): bool
    {
        return array_any($this->of($operation), fn($message) => [] !== new ReflectionClass($message)->getAttributes(RequiresPermission::class));
    }
}
