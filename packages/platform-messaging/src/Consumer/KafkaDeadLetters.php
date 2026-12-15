<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\Messaging\Outbox\EventTopics;
use Psr\Log\LoggerInterface;
use RdKafka\Conf;
use RdKafka\Exception as KafkaException;
use RdKafka\Message;
use RdKafka\Producer;
use RdKafka\ProducerTopic;

/**
 * An idempotent librdkafka producer of dead letters, keyed as the record they carry, which waits for the report of
 * every dead letter it sends.
 */
#[WorkerState(reason: 'The producer of dead letters lives as long as the consumer process; it holds no state of a message once send() returns.')]
final class KafkaDeadLetters implements DeadLetters
{
    /**
     * Confirmation by every in-sync replica without duplicates, a bounded local timeout, after which the consumer
     * tries again, and the partitioner of the Java client.
     */
    public const array SETTINGS = [
        'enable.idempotence' => 'true',
        'acks' => 'all',
        'message.timeout.ms' => '10000',
        'partitioner' => 'murmur2_random',
    ];

    private const int FLUSH_MILLISECONDS = 15000;

    private ?Producer $producer = null;
    /** @var array<string, ProducerTopic> */
    private array $topics = [];
    /** @var list<int> */
    private array $reports = [];

    /**
     * @param array<string, string> $settings librdkafka settings, bootstrap.servers among them
     */
    public function __construct(
        private readonly array $settings,
        private readonly LoggerInterface $logger,
    ) {}

    public function send(Record $record, DeadLetter $letter): void
    {
        $this->producer ??= $this->open();
        $name = $record->topic . EventTopics::DEAD_LETTERS;
        $topic = $this->topics[$name] ??= $this->producer->newTopic($name);
        try {
            $topic->producev(RD_KAFKA_PARTITION_UA, 0, $record->value, $record->key, $letter->headers($record));
        } catch (KafkaException $exception) {
            throw new DeadLetterFailed(sprintf('The producer refused the dead letter of %s: %s', $record->position(), $exception->getMessage()), previous: $exception);
        }
        $this->producer->flush(self::FLUSH_MILLISECONDS);
        $report = array_shift($this->reports);
        $this->reports = [];
        if (RD_KAFKA_RESP_ERR_NO_ERROR !== $report) {
            $this->close();

            throw new DeadLetterFailed(sprintf('The broker did not confirm the dead letter of %s: %s', $record->position(), null === $report ? 'no report' : rd_kafka_err2str($report)));
        }
    }

    private function open(): Producer
    {
        $conf = new Conf();
        foreach ([...$this->settings, ...self::SETTINGS] as $name => $value) {
            $conf->set($name, $value);
        }
        $conf->setDrMsgCb(function (Producer $producer, Message $message): void {
            $this->reports[] = $message->err;
        });
        $conf->setErrorCb(function (mixed $kafka, int $error, string $reason): void {
            $this->logger->warning('The Kafka producer of dead letters reported {error}: {reason}', ['error' => rd_kafka_err2str($error), 'reason' => $reason, 'code' => $error]);
        });

        return new Producer($conf);
    }

    private function close(): void
    {
        $this->producer?->purge(RD_KAFKA_PURGE_F_QUEUE | RD_KAFKA_PURGE_F_INFLIGHT);
        $this->producer?->flush(1000);
        $this->producer = null;
        $this->topics = [];
        $this->reports = [];
    }
}
