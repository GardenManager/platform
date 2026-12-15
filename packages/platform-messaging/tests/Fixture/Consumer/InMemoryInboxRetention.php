<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture\Consumer;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\ConnectionException;
use GardenManager\Platform\Messaging\Consumer\InboxRetentionRepository;

/**
 * Inbox rows by the time they were processed; with $down, pruning fails as a lost database would.
 */
final class InMemoryInboxRetention implements InboxRetentionRepository
{
    /** @var list<DateTimeImmutable> */
    public array $rows = [];
    /** @var list<array{before: DateTimeImmutable, limit: int}> */
    public array $prunings = [];
    public ?ConnectionException $down = null;

    public function prune(DateTimeImmutable $before, int $limit): int
    {
        $this->prunings[] = ['before' => $before, 'limit' => $limit];
        if (null !== $this->down) {
            throw $this->down;
        }
        $deleted = 0;
        $kept = [];
        foreach ($this->rows as $processed) {
            if ($deleted < $limit && $processed < $before) {
                ++$deleted;
            } else {
                $kept[] = $processed;
            }
        }
        $this->rows = $kept;

        return $deleted;
    }
}
