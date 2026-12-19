<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\DeadLetter;

use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\Messaging\Consumer\KafkaDeadLetters;
use GardenManager\Platform\Messaging\Kafka\KafkaLog;
use RdKafka\Conf;
use RdKafka\Exception as KafkaException;
use RdKafka\Message;
use RdKafka\Producer;
use RdKafka\ProducerTopic;

/**
 * An idempotent librdkafka producer that sends a record back to its topic, keyed as before, and waits for its report.
 */
#[WorkerState(reason: 'The producer lives as long as the replay process; it holds no state of a record once send() returns.')]
final class KafkaReplayPublisher implements ReplayPublisher
{
    /**
     * The client in the context of its log lines.
     */
    public const string CLIENT = 'replay-producer';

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
        private readonly KafkaLog $log,
    ) {}

    public function send(string $topic, ?string $key, ?string $value, array $headers): void
    {
        $this->producer ??= $this->open();
        $handle = $this->topics[$topic] ??= $this->producer->newTopic($topic);
        try {
            $handle->producev(RD_KAFKA_PARTITION_UA, 0, $value, $key, $headers);
        } catch (KafkaException $exception) {
            throw new ReplayFailed(sprintf('The producer refused the record for %s: %s', $topic, $exception->getMessage()), previous: $exception);
        }
        $this->producer->flush(self::FLUSH_MILLISECONDS);
        $report = array_shift($this->reports);
        $this->reports = [];
        if (RD_KAFKA_RESP_ERR_NO_ERROR !== $report) {
            $this->close();

            throw new ReplayFailed(sprintf('The broker did not confirm the record for %s: %s', $topic, null === $report ? 'no report' : rd_kafka_err2str($report)));
        }
    }

    public function poll(): void
    {
        $this->producer?->poll(0);
    }

    private function open(): Producer
    {
        $conf = new Conf();
        foreach ([...$this->settings, ...KafkaDeadLetters::SETTINGS] as $name => $value) {
            $conf->set($name, $value);
        }
        $conf->setDrMsgCb(function (Producer $producer, Message $message): void {
            $this->reports[] = $message->err;
        });
        $this->log->attach($conf, self::CLIENT);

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
