<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Health;

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Answers while the process serves requests; it checks no dependency.
 */
final readonly class LivenessController
{
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(['status' => 'pass'], headers: ['Cache-Control' => 'no-store']);
    }
}
