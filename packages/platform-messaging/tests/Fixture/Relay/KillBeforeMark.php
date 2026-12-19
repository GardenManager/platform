<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Relay;

use GardenManager\Platform\Messaging\Relay\Backlog;
use GardenManager\Platform\Messaging\Relay\OutboxRepository;
use Psr\Log\LoggerInterface;

/**
 * An outbox whose relay dies by SIGKILL between the delivery reports and the mark, as a crashed process would.
 */
final readonly class KillBeforeMark implements OutboxRepository
{
    public function __construct(
        private OutboxRepository $outbox,
        private LoggerInterface $logger,
    ) {}

    public function pending(int $limit): array
    {
        return $this->outbox->pending($limit);
    }

    public function markPublished(array $positions): void
    {
        $this->logger->warning('Killing the relay before it marks {count} confirmed events.', ['count' => count($positions)]);
        posix_kill(posix_getpid(), SIGKILL);
    }

    public function deletePublished(): int
    {
        return $this->outbox->deletePublished();
    }

    public function backlog(): Backlog
    {
        return $this->outbox->backlog();
    }
}
