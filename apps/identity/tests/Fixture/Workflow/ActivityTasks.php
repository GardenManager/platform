<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use GardenManager\Platform\Temporal\Trace\TraceHeader;
use LogicException;
use Temporal\Api\Common\V1\Header;
use Temporal\Api\Common\V1\Payload;
use Temporal\Api\Common\V1\Payloads;
use Temporal\Api\Failure\V1\Failure;
use Temporal\Worker\Transport\CommandBatch;
use Temporal\Worker\Transport\HostConnectionInterface;
use Throwable;

/**
 * Stands in for RoadRunner: hands a worker one activity task after the other, in the JSON that the SDK
 * reads without RR_CODEC, and keeps its answers.
 */
final class ActivityTasks implements HostConnectionInterface
{
    /** @var list<CommandBatch> */
    private array $tasks = [];
    /** @var list<string> */
    private array $answers = [];

    public function __construct(
        private readonly string $taskQueue,
    ) {}

    public function add(string $activity, mixed ...$arguments): void
    {
        $this->addWithHeader(null, $activity, ...$arguments);
    }

    /**
     * Adds a task of a workflow that was started in the trace of $traceparent.
     */
    public function addInTrace(string $traceparent, string $activity, mixed ...$arguments): void
    {
        $payload = new Payload(['metadata' => ['encoding' => 'json/plain'], 'data' => json_encode(['traceparent' => $traceparent], \JSON_THROW_ON_ERROR)]);
        $this->addWithHeader(new Header(['fields' => [TraceHeader::NAME => $payload]]), $activity, ...$arguments);
    }

    private function addWithHeader(?Header $header, string $activity, mixed ...$arguments): void
    {
        $number = count($this->tasks) + 1;
        $time = new \DateTimeImmutable()->format(\DATE_RFC3339);
        $payloads = array_map(
            static fn(mixed $argument): Payload => new Payload(['metadata' => ['encoding' => 'json/plain'], 'data' => json_encode($argument, \JSON_THROW_ON_ERROR)]),
            array_values($arguments),
        );
        $command = [
            'id' => $number,
            'command' => 'InvokeActivity',
            'options' => ['info' => [
                'TaskToken' => base64_encode('task-' . $number),
                'WorkflowType' => ['Name' => 'test'],
                'WorkflowNamespace' => 'test',
                'WorkflowExecution' => ['ID' => 'test', 'RunID' => 'test'],
                'ActivityID' => (string) $number,
                'ActivityType' => ['Name' => $activity],
                'TaskQueue' => $this->taskQueue,
                'HeartbeatTimeout' => 0,
                'ScheduledTime' => $time,
                'StartedTime' => $time,
                'Deadline' => $time,
                'Attempt' => 1,
            ]],
            'payloads' => base64_encode(new Payloads(['payloads' => $payloads])->serializeToString()),
        ] + (null === $header ? [] : ['header' => base64_encode($header->serializeToString())]);
        $this->tasks[] = new CommandBatch(json_encode([$command], \JSON_THROW_ON_ERROR), ['taskQueue' => $this->taskQueue, 'tickTime' => $time]);
    }

    public function waitBatch(): ?CommandBatch
    {
        return array_shift($this->tasks);
    }

    public function send(string $frame): void
    {
        $this->answers[] = $frame;
    }

    public function error(Throwable $error): void
    {
        throw $error;
    }

    /**
     * The result of each task in order, or the message of its failure.
     *
     * @return list<mixed>
     */
    public function results(): array
    {
        return array_map(static function (string $answer): mixed {
            $commands = json_decode($answer, true, flags: \JSON_THROW_ON_ERROR);
            $command = is_array($commands) ? $commands[0] ?? null : null;
            if (is_array($command) && is_string($command['failure'] ?? null)) {
                $failure = new Failure();
                $failure->mergeFromString((string) base64_decode($command['failure'], true));

                return $failure->getMessage();
            }
            if (!is_array($command) || !is_string($command['payloads'] ?? null)) {
                throw new LogicException('The worker answered an activity task with neither a result nor a failure.');
            }
            $payloads = new Payloads();
            $payloads->mergeFromString((string) base64_decode($command['payloads'], true));
            foreach ($payloads->getPayloads() as $payload) {
                return json_decode($payload->getData(), true, flags: \JSON_THROW_ON_ERROR);
            }

            return null;
        }, $this->answers);
    }
}
