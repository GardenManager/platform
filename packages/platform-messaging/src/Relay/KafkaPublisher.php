<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Relay;

use Psr\Log\LoggerInterface;
use RdKafka\Conf;
use RdKafka\Exception as KafkaException;
use RdKafka\Message;
use RdKafka\Producer;
use RdKafka\ProducerTopic;
use Symfony\Contracts\Service\ResetInterface;

/**
 * An idempotent librdkafka producer: every event is a record of the topic of its row, keyed by its aggregate, with
 * the trace context of its command in the traceparent header. The opaque of a record is the position of its row, which
 * matches the delivery report to the row.
 */
final class KafkaPublisher implements Publisher, ResetInterface
{
    /**
     * Settings the relay depends on: per-partition order without gaps, confirmation by every in-sync replica, no local
     * timeout, which librdkafka would report as a failure after later records of the partition succeeded, and the
     * partitioner of the Java client, which Debezium uses.
     */
    public const array SETTINGS = [
        'enable.idempotence' => 'true',
        'acks' => 'all',
        'enable.gapless.guarantee' => 'true',
        'message.timeout.ms' => '0',
        'partitioner' => 'murmur2_random',
    ];

    /**
     * Settings the relay owns as well: the brokers come from their own option, and a report for every delivery.
     */
    public const array RESERVED = ['bootstrap.servers' => true, 'delivery.report.only.error' => true];

    private const string CONTENT_TYPE = 'application/cloudevents+json; charset=UTF-8';
    private const int ABANDON_MILLISECONDS = 1000;

    private ?Producer $producer = null;
    /** @var array<string, ProducerTopic> */
    private array $topics = [];
    /** @var array<int, true> */
    private array $outstanding = [];
    /** @var array<int, int> */
    private array $reports = [];

    /**
     * @param array<string, string> $settings librdkafka settings, bootstrap.servers among them, without those of SETTINGS
     */
    public function __construct(
        private readonly array $settings,
        private readonly LoggerInterface $logger,
    ) {}

    public function send(PendingEvent $event): void
    {
        $this->producer ??= $this->open();
        $topic = $this->topics[$event->topic] ??= $this->producer->newTopic($event->topic);
        $headers = ['traceparent' => $event->traceparent, 'content-type' => self::CONTENT_TYPE];
        while (true) {
            try {
                $topic->producev(RD_KAFKA_PARTITION_UA, 0, $event->payload, $event->key, $headers, 0, (string) $event->position);
                break;
            } catch (KafkaException $exception) {
                if (RD_KAFKA_RESP_ERR__QUEUE_FULL !== $exception->getCode()) {
                    throw new PublishFailed(sprintf('The producer refused the outbox event at position %d: %s', $event->position, $exception->getMessage()), previous: $exception);
                }
                $this->producer->poll(100);
            }
        }
        $this->outstanding[$event->position] = true;
    }

    public function wait(int $milliseconds): array
    {
        // A flush sends what is queued at once, past linger.ms, so a wait of 0 only serves the reports that arrived.
        if (null !== $this->producer && [] !== $this->outstanding && $milliseconds > 0) {
            $this->producer->flush($milliseconds);
        } elseif (null !== $this->producer) {
            $this->producer->poll(0);
        }
        $reports = $this->reports;
        $this->reports = [];

        return $reports;
    }

    public function outstanding(): int
    {
        return count($this->outstanding);
    }

    public function abandon(): array
    {
        if (null !== $this->producer && [] !== $this->outstanding) {
            $this->producer->purge(RD_KAFKA_PURGE_F_QUEUE | RD_KAFKA_PURGE_F_INFLIGHT);
            $this->producer->flush(self::ABANDON_MILLISECONDS);
        }
        $reports = $this->wait(0);
        foreach (array_keys($this->outstanding) as $position) {
            $reports[$position] = RD_KAFKA_RESP_ERR__PURGE_QUEUE;
        }
        $this->outstanding = [];

        return $reports;
    }

    public function restart(): void
    {
        $this->abandon();
        $this->topics = [];
        $this->producer = null;
    }

    public function reset(): void
    {
        $this->restart();
    }

    private function open(): Producer
    {
        $conf = new Conf();
        foreach ([...$this->settings, ...self::SETTINGS] as $name => $value) {
            $conf->set($name, $value);
        }
        $conf->setDrMsgCb(function (Producer $producer, Message $message): void {
            $position = (int) $message->opaque;
            unset($this->outstanding[$position]);
            $this->reports[$position] = $message->err;
        });
        $conf->setErrorCb(function (mixed $kafka, int $error, string $reason): void {
            $this->logger->warning('The Kafka producer reported {error}: {reason}', ['error' => rd_kafka_err2str($error), 'reason' => $reason, 'code' => $error]);
        });

        return new Producer($conf);
    }
}
