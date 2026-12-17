<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\DeadLetter;

use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;

/**
 * The counters of the replay by the topic of the original records: the dead letters it sent back, those it left in
 * the dead-letter topic and those it stopped at to wait for a later run. A process that runs the replay once and exits
 * starts them from zero, so it exports them with delta temporality, and sum_over_time() totals its runs.
 */
final readonly class ReplayMetrics
{
    public const string REPLAYED = 'dead_letters.replayed';
    public const string LEFT = 'dead_letters.left';
    public const string WAITING = 'dead_letters.waiting';

    private CounterInterface $replayed;
    private CounterInterface $left;
    private CounterInterface $waiting;

    public function __construct(MeterProviderInterface $meters, private string $group)
    {
        $meter = $meters->getMeter('garden-manager/dead-letter-replay');
        $this->replayed = $meter->createCounter(self::REPLAYED, '{record}', 'Dead letters the replay sent back to their topic');
        $this->left = $meter->createCounter(self::LEFT, '{record}', 'Dead letters the replay left in the dead-letter topic');
        $this->waiting = $meter->createCounter(self::WAITING, '{record}', 'Dead letters a run of the replay stopped at, for a later run to decide again');
    }

    public function count(ReplayDecision $decision, string $topic): void
    {
        $counter = match ($decision) {
            ReplayDecision::Replay => $this->replayed,
            ReplayDecision::Leave => $this->left,
            ReplayDecision::Wait => $this->waiting,
        };
        $counter->add(1, ['messaging.consumer.group.name' => $this->group, 'messaging.destination.name' => $topic]);
    }
}
