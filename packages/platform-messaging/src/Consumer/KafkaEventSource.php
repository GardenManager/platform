<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use GardenManager\PHPStan\WorkerState;
use LogicException;
use Psr\Log\LoggerInterface;
use RdKafka\Conf;
use RdKafka\Exception as KafkaException;
use RdKafka\KafkaConsumer;
use RdKafka\TopicPartition;
use RuntimeException;

/**
 * A member of a consumer group of librdkafka that commits only what the consumer asks it to. A revoke starts a new
 * generation: the records of earlier ones are no longer the member's, and the next member reads them again from
 * the committed offset.
 */
#[WorkerState(reason: 'The member of the group lives as long as the consumer process; the services of each message are reset around it.')]
final class KafkaEventSource implements EventSource
{
    /**
     * Settings the consumer depends on: offsets stored and committed only by commit(), a new group reading from the
     * start of the retention, and the eager assignment the rebalance callback serves.
     */
    public const array SETTINGS = [
        'enable.auto.commit' => 'false',
        'enable.auto.offset.store' => 'false',
        'auto.offset.reset' => 'earliest',
        'partition.assignment.strategy' => 'range,roundrobin',
        'enable.partition.eof' => 'false',
    ];

    /**
     * Settings the consumer owns as well: the brokers and the group come from their own options.
     */
    public const array RESERVED = ['bootstrap.servers' => true, 'group.id' => true];

    private const int METADATA_MILLISECONDS = 2000;

    private ?KafkaConsumer $consumer = null;
    private int $generation = 0;
    private bool $paused = false;
    /** @var list<TopicPartition> */
    private array $assignment = [];

    /**
     * @param array<string, string> $settings librdkafka settings, bootstrap.servers and group.id among them
     * @param list<string>          $topics
     */
    public function __construct(
        private readonly array $settings,
        private readonly array $topics,
        private readonly LoggerInterface $logger,
    ) {}

    public function open(): void
    {
        if (null !== $this->consumer) {
            return;
        }
        $conf = new Conf();
        foreach ([...$this->settings, ...self::SETTINGS] as $name => $value) {
            $conf->set($name, $value);
        }
        $conf->setRebalanceCb($this->rebalance(...));
        $conf->setErrorCb(function (mixed $kafka, int $error, string $reason): void {
            $this->logger->warning('The Kafka consumer reported {error}: {reason}', ['error' => rd_kafka_err2str($error), 'reason' => $reason, 'code' => $error]);
        });
        $this->consumer = new KafkaConsumer($conf);
        $this->consumer->subscribe($this->topics);
    }

    public function receive(int $milliseconds): ?Record
    {
        $message = $this->consumer()->consume($milliseconds);

        switch ($message->err) {
            case RD_KAFKA_RESP_ERR_NO_ERROR:
                return new Record(
                    (string) $message->topic_name,
                    $message->partition,
                    $message->offset,
                    $message->key,
                    $message->payload,
                    self::headers($message->headers),
                    $this->generation,
                );
            case RD_KAFKA_RESP_ERR__TIMED_OUT:
            case RD_KAFKA_RESP_ERR__PARTITION_EOF:
                return null;
            case RD_KAFKA_RESP_ERR__MAX_POLL_EXCEEDED:
                $this->logger->warning('The event consumer left its group after max.poll.interval.ms without a poll; it joins again.');

                return null;
            case RD_KAFKA_RESP_ERR__FATAL:
                throw new RuntimeException('The Kafka consumer failed: ' . $message->errstr());
            default:
                $this->logger->warning('The Kafka consumer reported {error}.', ['error' => $message->errstr(), 'code' => $message->err]);

                return null;
        }
    }

    public function owns(Record $record): bool
    {
        return null !== $this->consumer && $record->generation === $this->generation;
    }

    public function commit(Record $record): bool
    {
        if (!$this->owns($record)) {
            return false;
        }
        try {
            $this->consumer()->commit([new TopicPartition($record->topic, $record->partition, $record->offset + 1)]);
        } catch (KafkaException $exception) {
            $this->logger->warning('The broker refused the offset after {position}: {error}', ['position' => $record->position(), 'error' => $exception->getMessage(), 'code' => $exception->getCode()]);

            return false;
        }

        return true;
    }

    public function pause(): void
    {
        $this->paused = true;
        if ([] !== $this->assignment) {
            $this->consumer()->pausePartitions($this->assignment);
        }
    }

    public function resume(): void
    {
        $this->paused = false;
        if ([] !== $this->assignment) {
            $this->consumer()->resumePartitions($this->assignment);
        }
    }

    public function lag(): array
    {
        if ([] === $this->assignment) {
            return [];
        }
        $lag = [];
        try {
            /** @var list<TopicPartition> $committed */
            $committed = $this->consumer()->getCommittedOffsets($this->assignment, self::METADATA_MILLISECONDS);
            foreach ($committed as $partition) {
                $topic = $partition->getTopic();
                $low = 0;
                $high = 0;
                $this->consumer()->queryWatermarkOffsets($topic, $partition->getPartition(), $low, $high, self::METADATA_MILLISECONDS);
                $low = is_int($low) ? $low : 0;
                $high = is_int($high) ? $high : 0;
                $offset = $partition->getOffset() < 0 ? $low : $partition->getOffset();
                $lag[] = ['topic' => $topic, 'partition' => $partition->getPartition(), 'records' => max(0, $high - $offset)];
            }
        } catch (KafkaException $exception) {
            $this->logger->info('The event consumer could not read its lag: {error}', ['error' => $exception->getMessage()]);

            return [];
        }

        return $lag;
    }

    public function close(): void
    {
        if (null === $this->consumer) {
            return;
        }
        try {
            $this->consumer->close();
        } finally {
            $this->consumer = null;
            $this->assignment = [];
            $this->paused = false;
            ++$this->generation;
        }
    }

    /**
     * @param list<TopicPartition>|null $partitions
     */
    private function rebalance(KafkaConsumer $consumer, int $error, ?array $partitions = null): void
    {
        $partitions ??= [];
        if (RD_KAFKA_RESP_ERR__ASSIGN_PARTITIONS === $error) {
            $consumer->assign($partitions);
            $this->assignment = $partitions;
            if ($this->paused && [] !== $partitions) {
                $consumer->pausePartitions($partitions);
            }
            $this->logger->info('The event consumer was assigned {partitions}.', ['partitions' => self::names($partitions)]);

            return;
        }
        ++$this->generation;
        $consumer->assign(null);
        $this->assignment = [];
        if (RD_KAFKA_RESP_ERR__REVOKE_PARTITIONS === $error) {
            $this->logger->info('The event consumer gave up {partitions}.', ['partitions' => self::names($partitions)]);
        } else {
            $this->logger->warning('The rebalance of the event consumer failed: {error}', ['error' => rd_kafka_err2str($error), 'code' => $error]);
        }
    }

    /**
     * @return array<string, string>
     */
    private static function headers(mixed $headers): array
    {
        $strings = [];
        foreach (is_array($headers) ? $headers : [] as $name => $value) {
            $strings[(string) $name] = is_scalar($value) ? (string) $value : '';
        }

        return $strings;
    }

    private function consumer(): KafkaConsumer
    {
        return $this->consumer ?? throw new LogicException('The event source is not open.');
    }

    /**
     * @param list<TopicPartition> $partitions
     *
     * @return list<string>
     */
    private static function names(array $partitions): array
    {
        return array_map(static fn(TopicPartition $partition): string => sprintf('%s/%d', $partition->getTopic(), $partition->getPartition()), $partitions);
    }
}
