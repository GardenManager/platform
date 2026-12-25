<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Fixture;

use Closure;
use DateTimeImmutable;
use GardenManager\Platform\Messaging\Relay\Backlog;
use GardenManager\Platform\Temporal\Starter\PendingStart;
use GardenManager\Platform\Temporal\Starter\StartRepository;

/**
 * Starts in memory, with the time of the next attempt of each. A hook runs before each read.
 */
final class ScriptedStarts implements StartRepository
{
    public const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    public const string PARENT_ID = '00f067aa0ba902b7';
    public const string TENANT_ID = '01MAP3JAMFH5BFRS1CY3KEY89T';

    /** @var array<int, PendingStart> */
    public array $pending = [];
    /** @var array<int, DateTimeImmutable> */
    public array $next = [];
    /** @var list<string> the reason of each refusal */
    public array $reasons = [];
    /** @var Closure(): void|null */
    public ?Closure $beforeRead = null;

    public function __construct(private readonly DateTimeImmutable $createdAt) {}

    public function add(int $position, string $workflowId): void
    {
        $this->pending[$position] = new PendingStart($position, sprintf('01a2ac39-2ac8-6cba-dbc6-%012d', $position), self::TENANT_ID, 'provisioning', $workflowId, 'identity', [], sprintf('00-%s-%s-01', self::TRACE_ID, self::PARENT_ID));
        $this->next[$position] = $this->createdAt;
    }

    public function due(DateTimeImmutable $now, int $limit): array
    {
        if (null !== $this->beforeRead) {
            ($this->beforeRead)();
        }
        ksort($this->pending);

        return array_slice(array_values(array_filter($this->pending, fn(PendingStart $start): bool => ($this->next[$start->position] ?? $now) <= $now)), 0, $limit);
    }

    public function confirm(PendingStart $start): void
    {
        unset($this->pending[$start->position], $this->next[$start->position]);
    }

    public function postpone(PendingStart $start, DateTimeImmutable $nextAttempt, string $reason): void
    {
        $this->reasons[] = $reason;
        $this->next[$start->position] = $nextAttempt;
        $this->pending[$start->position] = new PendingStart($start->position, $start->id, $start->tenantId, $start->workflowType, $start->workflowId, $start->taskQueue, $start->input, $start->traceparent, $start->refusals + 1);
    }

    public function backlog(): Backlog
    {
        return new Backlog(count($this->pending), [] === $this->pending ? null : $this->createdAt);
    }
}
