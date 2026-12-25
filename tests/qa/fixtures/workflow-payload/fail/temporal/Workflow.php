<?php

declare(strict_types=1);

namespace Temporal;

final class Workflow
{
    /** @var array<string, callable> */
    private static array $handlers = [];

    public static function registerSignal(string $name, callable $handler): int
    {
        self::$handlers[$name] = $handler;

        return count(self::$handlers);
    }
}
