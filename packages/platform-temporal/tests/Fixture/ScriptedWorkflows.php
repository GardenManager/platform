<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Fixture;

use Closure;
use DateTimeImmutable;
use GardenManager\Platform\Temporal\Starter\PendingStart;
use GardenManager\Platform\Temporal\Starter\WorkflowService;
use Symfony\Component\Clock\ClockInterface;

/**
 * A workflow service that runs each id once and records the attempts, which $answer can fail.
 */
final class ScriptedWorkflows implements WorkflowService
{
    /** @var list<array{string, string}> the workflow id and the time of each attempt */
    public array $attempts = [];
    /** @var array<string, true> */
    public array $executions = [];
    /** @var Closure(PendingStart, DateTimeImmutable): void|null */
    public ?Closure $answer = null;

    public function __construct(private readonly ClockInterface $clock) {}

    public function start(PendingStart $start): bool
    {
        $now = $this->clock->now();
        $this->attempts[] = [$start->workflowId, $now->format('H:i:s')];
        if (null !== $this->answer) {
            ($this->answer)($start, $now);
        }
        $new = !isset($this->executions[$start->workflowId]);
        $this->executions[$start->workflowId] = true;

        return $new;
    }
}
