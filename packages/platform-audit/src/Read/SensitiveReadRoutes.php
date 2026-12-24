<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Read;

use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\RouteAuditTable;
use GardenManager\Platform\Persistence\Http\WritableReads;

/**
 * The request transaction of a sensitive read takes the outbox row that records it.
 */
final readonly class SensitiveReadRoutes implements WritableReads
{
    public function __construct(private RouteAuditTable $routes) {}

    public function includes(string $route): bool
    {
        return AuditClassification::SensitiveRead === $this->routes->of($route)->classification;
    }
}
