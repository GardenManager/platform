<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Fixture;

use DateTimeImmutable;
use GardenManager\Platform\Messaging\Relay\Backlog;
use GardenManager\Platform\Temporal\Starter\PendingStart;
use GardenManager\Platform\Temporal\Starter\StartRepository;
use Psr\Log\LoggerInterface;

/**
 * Starts whose starter dies by SIGKILL between the answer of Temporal and the removal, as a crashed process would.
 */
final readonly class KillBeforeConfirm implements StartRepository
{
    public function __construct(
        private StartRepository $starts,
        private LoggerInterface $logger,
    ) {}

    public function due(DateTimeImmutable $now, int $limit): array
    {
        return $this->starts->due($now, $limit);
    }

    public function confirm(PendingStart $start): void
    {
        $this->logger->warning('Killing the starter before it removes the start of {workflow_id}.', ['workflow_id' => $start->workflowId]);
        posix_kill(posix_getpid(), SIGKILL);
    }

    public function postpone(PendingStart $start, DateTimeImmutable $nextAttempt, string $reason): void
    {
        $this->starts->postpone($start, $nextAttempt, $reason);
    }

    public function backlog(): Backlog
    {
        return $this->starts->backlog();
    }
}
