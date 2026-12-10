<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Health;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Answers 200 when every readiness check passes and 503 otherwise, with the result of each check.
 */
final readonly class ReadinessController
{
    /**
     * @param iterable<ReadinessCheck> $checks
     */
    public function __construct(
        private iterable $checks,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    public function __invoke(): JsonResponse
    {
        $results = [];
        $ready = true;
        foreach ($this->checks as $check) {
            try {
                $check->check();
                $results[$check->name()] = 'pass';
            } catch (Throwable $exception) {
                $this->logger->warning('The readiness check {check} failed.', ['check' => $check->name(), 'exception' => $exception]);
                $results[$check->name()] = 'fail';
                $ready = false;
            }
        }

        return new JsonResponse(
            ['status' => $ready ? 'pass' : 'fail', 'checks' => (object) $results],
            $ready ? 200 : 503,
            ['Cache-Control' => 'no-store'],
        );
    }
}
