<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Log;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tells whether the main request is one to a health endpoint, whose records below a warning are not written.
 */
final readonly class HealthCheckRequests
{
    public function __construct(
        private ?RequestStack $requests = null,
    ) {}

    public function isCurrent(): bool
    {
        return str_starts_with($this->requests?->getMainRequest()?->getPathInfo() ?? '', '/health/');
    }
}
