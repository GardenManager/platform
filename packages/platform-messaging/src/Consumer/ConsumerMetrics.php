<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\GaugeInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;

/**
 * The counters of a consumer, by topic: the records it processed, by outcome, the attempts it retried and the records
 * it dead-lettered, by reason; and the lag of each partition it is assigned.
 */
final readonly class ConsumerMetrics
{
    public const string PROCESSED = 'consumer.processed';
    public const string RETRIED = 'consumer.retried';
    public const string DEAD_LETTERED = 'consumer.dead_lettered';
    public const string LAG = 'consumer.lag';

    public const string HANDLED = 'handled';
    public const string DUPLICATE = 'duplicate';
    public const string IGNORED = 'ignored';

    private CounterInterface $processed;
    private CounterInterface $retried;
    private CounterInterface $deadLettered;
    private GaugeInterface $lag;

    public function __construct(MeterProviderInterface $meters, private string $group)
    {
        $meter = $meters->getMeter('garden-manager/event-consumer');
        $this->processed = $meter->createCounter(self::PROCESSED, '{record}', 'Records the consumer processed: handled, duplicate or ignored');
        $this->retried = $meter->createCounter(self::RETRIED, '{attempt}', 'Attempts of a handler after a failed one');
        $this->deadLettered = $meter->createCounter(self::DEAD_LETTERED, '{record}', 'Records the consumer sent to the dead-letter topic');
        $this->lag = $meter->createGauge(self::LAG, '{record}', 'Records of a partition after the committed offset of the group');
    }

    public function processed(Record $record, string $outcome): void
    {
        $this->processed->add(1, [...$this->attributes($record), 'outcome' => $outcome]);
    }

    public function retried(Record $record): void
    {
        $this->retried->add(1, $this->attributes($record));
    }

    public function deadLettered(Record $record, DeadLetterReason $reason): void
    {
        $this->deadLettered->add(1, [...$this->attributes($record), 'reason' => $reason->value]);
    }

    /**
     * @param list<array{topic: string, partition: int, records: int}> $lag
     */
    public function lag(array $lag): void
    {
        foreach ($lag as $partition) {
            $this->lag->record($partition['records'], [
                'messaging.consumer.group.name' => $this->group,
                'messaging.destination.name' => $partition['topic'],
                'messaging.destination.partition.id' => (string) $partition['partition'],
            ]);
        }
    }

    /**
     * @return array<non-empty-string, string>
     */
    private function attributes(Record $record): array
    {
        return ['messaging.consumer.group.name' => $this->group, 'messaging.destination.name' => $record->topic];
    }
}
