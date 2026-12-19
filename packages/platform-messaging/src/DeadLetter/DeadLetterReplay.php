<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\DeadLetter;

use GardenManager\Platform\Messaging\Outbox\EventTopics;
use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use LogicException;
use Psr\Log\LoggerInterface;

/**
 * Sends dead letters of the consumer of a service back to their topic, as its selector decides, in a group of its own.
 *
 * A run reads the dead-letter topics of the consumer's topics from the committed offsets of the replay's group up to
 * the end each partition had when the run began, in the order of each partition. It offers the selector only a dead
 * letter that the consumer's group wrote for the topic of its dead-letter topic, and leaves every other one. It sends
 * a dead letter to replay back to its topic with its value, key and headers without the dlq- ones, waits until the
 * broker confirms it and then commits past it; it commits past a dead letter to leave; at one to wait it stops reading
 * that partition, so that the next run decides again. A run that stops between the send and the commit sends the
 * record again in the next run, where the inbox of the consumer absorbs it. A replayed record comes after the records
 * that followed it on its topic. Each run exports the counters of what it did.
 */
final readonly class DeadLetterReplay
{
    public function __construct(
        private DeadLetterStream $stream,
        private ReplayPublisher $publisher,
        private ReplayMetrics $metrics,
        private LoggerInterface $logger,
        private ReplayOptions $options,
    ) {}

    /**
     * @throws ReplayFailed when the broker fails it; what the run did before stays committed
     */
    public function run(DeadLetterSelector $selector): ReplayReport
    {
        $origins = [];
        foreach ($this->options->topics as $topic) {
            $origins[$topic . EventTopics::DEAD_LETTERS] = $topic;
        }
        $report = new ReplayReport();
        try {
            $this->stream->open(array_keys($origins));
            while (null !== $record = $this->stream->next($this->options->timeout)) {
                $this->publisher->poll();
                $origin = $origins[$record->topic] ?? throw new LogicException(sprintf('The replay read %s, which is no dead-letter topic of its consumer.', $record->position()));
                $letter = new DeadLetterRecord($record);
                $decision = $letter->originTopic() === $origin && $letter->group() === $this->options->group ? $selector->select($letter) : ReplayDecision::Leave;
                $this->apply($decision, $letter, $origin);
                $report = $report->with($decision);
            }
        } finally {
            $this->stream->close();
            Telemetry::flush();
        }
        $this->logger->info('The replay of the dead letters of {group} sent {replayed} back, left {left} and stopped at {waiting}.', [
            'group' => $this->options->group,
            'replayed' => $report->replayed,
            'left' => $report->left,
            'waiting' => $report->waiting,
        ]);

        return $report;
    }

    private function apply(ReplayDecision $decision, DeadLetterRecord $letter, string $origin): void
    {
        $record = $letter->record;
        $context = ['position' => $record->position(), 'topic' => $origin, 'reason' => $letter->record->header('dlq-reason'), 'dead_letter_group' => $letter->group()];
        switch ($decision) {
            case ReplayDecision::Replay:
                $this->publisher->send($origin, $record->key, $record->value, $letter->originalHeaders());
                $this->stream->commit($record);
                $this->logger->notice('The replay sent the dead letter at {position} back to {topic}.', $context);

                break;
            case ReplayDecision::Leave:
                $this->stream->commit($record);
                $this->logger->info('The replay left the dead letter at {position} in its topic.', $context);

                break;
            case ReplayDecision::Wait:
                $this->stream->hold($record);
                $this->logger->warning('The dead letter at {position} waits for a later run of the replay, which reads its partition no further meanwhile.', $context);

                break;
        }
        $this->metrics->count($decision, $origin);
    }
}
