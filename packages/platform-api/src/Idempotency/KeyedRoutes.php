<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Idempotency;

/**
 * Which routes need an Idempotency-Key: every POST but those the application exempts by name, each with a reason.
 */
final readonly class KeyedRoutes
{
    /**
     * @param array<string, string> $exempt reasons by route name
     */
    public function __construct(
        private array $exempt = [],
    ) {}

    public function needKey(string $method, string $route): bool
    {
        return 'POST' === $method && !isset($this->exempt[$route]);
    }

    /**
     * @return list<string> the names of the exempt routes
     */
    public function exempt(): array
    {
        return array_keys($this->exempt);
    }
}
