<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\BestEffort;

use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\Messaging\Kafka\KafkaLog;
use GardenManager\Platform\Messaging\Outbox\EncodedEvent;
use GardenManager\Platform\Messaging\Relay\KafkaPublisher;
use GardenManager\Platform\Messaging\Relay\PublishFailed;
use RdKafka\Conf;
use RdKafka\Exception as KafkaException;
use RdKafka\Message;
use RdKafka\Producer;
use RdKafka\ProducerTopic;

/**
 * An idempotent librdkafka producer that a worker keeps across requests. It sends one event at a time, waits for the
 * broker to confirm it, at most the flush timeout, and then takes it out of its queue, so no event of one request is
 * left for the next one.
 */
#[WorkerState(reason: 'The producer keeps its connection across requests; publish() leaves its queue empty.')]
final class KafkaBestEffortPublisher implements BestEffortPublisher
{
    public const int DEFAULT_FLUSH_TIMEOUT = 100;

    /**
     * Settings the publisher depends on: confirmation by every in-sync replica, no wait for more events, the partitioner
     * of the relay, and a broker that is back found within a second.
     */
    public const array SETTINGS = [
        'enable.idempotence' => 'true',
        'acks' => 'all',
        'linger.ms' => '0',
        'partitioner' => 'murmur2_random',
        'reconnect.backoff.max.ms' => '1000',
    ];

    /**
     * The client in the context of its log lines.
     */
    public const string CLIENT = 'best-effort';

    /**
     * How long the producer may take to report the events it was told to give up.
     */
    private const int PURGE_MILLISECONDS = 20;

    private ?Producer $producer = null;
    /** @var array<string, ProducerTopic> */
    private array $topics = [];
    private bool $confirmed = false;

    /**
     * @param array<string, string> $settings      librdkafka settings, bootstrap.servers among them, without those of SETTINGS
     * @param int                   $maxEventBytes the largest event the encoder gives
     * @param int                   $flushTimeout  milliseconds
     */
    public function __construct(
        private readonly array $settings,
        private readonly int $maxEventBytes,
        private readonly int $flushTimeout,
        private readonly KafkaLog $log,
    ) {}

    public function publish(EncodedEvent $event): bool
    {
        $this->confirmed = false;
        try {
            $producer = $this->producer ??= $this->open();
            $topic = $this->topics[$event->topic] ??= $producer->newTopic($event->topic);
            $topic->producev(
                RD_KAFKA_PARTITION_UA,
                0,
                $event->payload,
                $event->key(),
                ['traceparent' => $event->traceparent, 'content-type' => KafkaPublisher::CONTENT_TYPE],
            );
        } catch (KafkaException $exception) {
            // A producer never recovers from a fatal error, so the next event opens another one.
            $this->forgetProducer();

            throw new PublishFailed(sprintf('The best-effort producer refused an event of %s: %s', $event->topic, $exception->getMessage()), previous: $exception);
        }
        $producer->flush($this->flushTimeout);
        if (!self::isIdle($producer)) {
            $producer->purge(RD_KAFKA_PURGE_F_QUEUE | RD_KAFKA_PURGE_F_INFLIGHT);
            $producer->flush(self::PURGE_MILLISECONDS);
            if (!self::isIdle($producer)) {
                $this->forgetProducer();
            }
        }

        return $this->confirmed;
    }

    private function forgetProducer(): void
    {
        $this->topics = [];
        $this->producer = null;
    }

    /**
     * @phpstan-impure
     */
    private static function isIdle(Producer $producer): bool
    {
        return 0 === $producer->getOutQLen();
    }

    private function open(): Producer
    {
        $conf = new Conf();
        $settings = [...$this->settings, ...self::SETTINGS, 'message.max.bytes' => (string) ($this->maxEventBytes + KafkaPublisher::RECORD_HEADROOM)];
        foreach ($settings as $name => $value) {
            $conf->set($name, $value);
        }
        $conf->setDrMsgCb(function (Producer $producer, Message $message): void {
            $this->confirmed = RD_KAFKA_RESP_ERR_NO_ERROR === $message->err;
        });
        $this->log->attach($conf, self::CLIENT);

        return new Producer($conf);
    }
}
