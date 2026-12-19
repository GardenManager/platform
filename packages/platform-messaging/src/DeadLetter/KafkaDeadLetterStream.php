<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\DeadLetter;

use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\Messaging\Consumer\Record;
use GardenManager\Platform\Messaging\Kafka\KafkaLog;
use LogicException;
use Psr\Log\LoggerInterface;
use RdKafka\Conf;
use RdKafka\Exception as KafkaException;
use RdKafka\KafkaConsumer;
use RdKafka\TopicPartition;

/**
 * The dead-letter topics through a librdkafka consumer that assigns itself every partition, outside any rebalance,
 * and commits the offsets of the replay's group only when asked. A partition ends at the high watermark it had when
 * the run opened it.
 */
#[WorkerState(reason: 'One run of the replay holds the consumer and the ends of the partitions it still reads, from open() to close().')]
final class KafkaDeadLetterStream implements DeadLetterStream
{
    /**
     * Settings the replay depends on: offsets committed only by commit(), a new group reading from the start of the
     * retention, and an event at the end of every partition.
     */
    public const array SETTINGS = [
        'enable.auto.commit' => 'false',
        'enable.auto.offset.store' => 'false',
        'auto.offset.reset' => 'earliest',
        'enable.partition.eof' => 'true',
    ];

    /**
     * The client in the context of its log lines.
     */
    public const string CLIENT = 'replay-consumer';

    private const int BROKER_MILLISECONDS = 10000;
    private const int POLL_MILLISECONDS = 500;

    private ?KafkaConsumer $consumer = null;
    /** @var array<string, array{topic: string, partition: int, end: int}> the partitions still to read, by name */
    private array $reading = [];

    /**
     * @param array<string, string> $settings librdkafka settings, bootstrap.servers and group.id among them
     */
    public function __construct(
        private readonly array $settings,
        private readonly LoggerInterface $logger,
        private readonly KafkaLog $log,
    ) {}

    public function open(array $topics): void
    {
        $conf = new Conf();
        foreach ([...$this->settings, ...self::SETTINGS] as $name => $value) {
            $conf->set($name, $value);
        }
        $this->log->attach($conf, self::CLIENT);
        $consumer = new KafkaConsumer($conf);
        $this->consumer = $consumer;
        $this->reading = [];
        try {
            $assignment = [];
            /** @var list<TopicPartition> $offsets */
            $offsets = $consumer->getCommittedOffsets($this->partitions($consumer, $topics), self::BROKER_MILLISECONDS);
            foreach ($offsets as $committed) {
                $topic = $committed->getTopic();
                $partition = $committed->getPartition();
                $low = 0;
                $high = 0;
                $consumer->queryWatermarkOffsets($topic, $partition, $low, $high, self::BROKER_MILLISECONDS);
                $start = max($committed->getOffset(), is_int($low) ? $low : 0);
                $end = is_int($high) ? $high : 0;
                if ($start < $end) {
                    $assignment[] = new TopicPartition($topic, $partition, $start);
                    $this->reading[self::name($topic, $partition)] = ['topic' => $topic, 'partition' => $partition, 'end' => $end];
                }
            }
            $consumer->assign($assignment);
        } catch (KafkaException $exception) {
            $this->close();

            throw new ReplayFailed('The broker did not open the dead-letter topics: ' . $exception->getMessage(), previous: $exception);
        }
    }

    public function next(int $milliseconds): ?Record
    {
        $deadline = microtime(true) + $milliseconds / 1000;
        while ([] !== $this->reading) {
            $left = (int) ceil(($deadline - microtime(true)) * 1000);
            if ($left <= 0) {
                throw new ReplayFailed(sprintf('The dead-letter topics delivered neither a record nor the end of %s within %d ms.', implode(', ', array_keys($this->reading)), $milliseconds));
            }
            $message = $this->consumer()->consume(min($left, self::POLL_MILLISECONDS));
            switch ($message->err) {
                case RD_KAFKA_RESP_ERR_NO_ERROR:
                    $topic = (string) $message->topic_name;
                    $reading = $this->reading[self::name($topic, $message->partition)] ?? null;
                    if (null === $reading) {
                        break;
                    }
                    if ($message->offset >= $reading['end'] - 1) {
                        $this->finish($topic, $message->partition);
                    }
                    if ($message->offset >= $reading['end']) {
                        break;
                    }

                    return new Record($topic, $message->partition, $message->offset, $message->key, $message->payload, self::headers($message->headers));
                case RD_KAFKA_RESP_ERR__PARTITION_EOF:
                    $this->finish((string) $message->topic_name, $message->partition);

                    break;
                case RD_KAFKA_RESP_ERR__TIMED_OUT:
                    break;
                case RD_KAFKA_RESP_ERR__FATAL:
                    throw new ReplayFailed('The Kafka consumer of the dead-letter replay failed: ' . $message->errstr());
                default:
                    $this->logger->warning('The Kafka consumer of the dead-letter replay reported {error}.', ['error' => $message->errstr(), 'code' => $message->err]);
            }
        }

        return null;
    }

    public function commit(Record $record): void
    {
        try {
            $this->consumer()->commit([new TopicPartition($record->topic, $record->partition, $record->offset + 1)]);
        } catch (KafkaException $exception) {
            throw new ReplayFailed(sprintf('The broker refused the offset after %s: %s', $record->position(), $exception->getMessage()), previous: $exception);
        }
    }

    public function hold(Record $record): void
    {
        $this->finish($record->topic, $record->partition);
    }

    public function close(): void
    {
        // Serves the lines librdkafka still holds, such as those of a broker it cannot reach; a record it fetches stays
        // uncommitted for the next run.
        $this->consumer?->consume(0);
        // ext-rdkafka closes and destroys the consumer when its last reference goes.
        $this->consumer = null;
        $this->reading = [];
    }

    /**
     * @param list<string> $topics
     *
     * @return list<TopicPartition>
     */
    private function partitions(KafkaConsumer $consumer, array $topics): array
    {
        $partitions = [];
        foreach ($topics as $topic) {
            foreach ($consumer->getMetadata(false, $consumer->newTopic($topic), self::BROKER_MILLISECONDS)->getTopics() as $metadata) {
                if ($metadata->getTopic() !== $topic) {
                    continue;
                }
                $error = $metadata->getErr();
                if (RD_KAFKA_RESP_ERR_NO_ERROR !== $error) {
                    throw new ReplayFailed(sprintf('The broker cannot give the dead-letter topic %s: %s', $topic, is_int($error) ? rd_kafka_err2str($error) : 'unknown error'));
                }
                foreach ($metadata->getPartitions() as $partition) {
                    $partitions[] = new TopicPartition($topic, $partition->getId());
                }
            }
        }

        return $partitions;
    }

    /**
     * Stops reading a partition, so that its records after this one stay where they are.
     */
    private function finish(string $topic, int $partition): void
    {
        unset($this->reading[self::name($topic, $partition)]);
        $this->consumer()->pausePartitions([new TopicPartition($topic, $partition)]);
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

    private static function name(string $topic, int $partition): string
    {
        return sprintf('%s/%d', $topic, $partition);
    }

    private function consumer(): KafkaConsumer
    {
        return $this->consumer ?? throw new LogicException('The dead-letter stream is not open.');
    }
}
