<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use GardenManager\Platform\Temporal\Trace\TenantHeader;
use GardenManager\Platform\Temporal\Trace\TraceHeader;
use LogicException;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Uuid;
use Temporal\Api\Common\V1\Header;
use Temporal\Api\Common\V1\Payload;
use Temporal\Api\Common\V1\Payloads;
use Temporal\Api\Failure\V1\Failure;
use Temporal\Worker\Transport\CommandBatch;
use Temporal\Worker\Transport\HostConnectionInterface;
use Temporal\WorkerFactory;
use Throwable;

/**
 * Stands in for RoadRunner: hands a worker one activity task after the other, in the JSON that the SDK
 * reads without RR_CODEC, and keeps its answers. The tasks are those of one run of a workflow.
 */
final class ActivityTasks implements HostConnectionInterface
{
    /** @var list<CommandBatch> */
    private array $tasks = [];
    /** @var list<string> */
    private array $answers = [];
    /** @var array{string, list<mixed>, ?Header}|null */
    private ?array $last = null;
    private int $number = 0;
    private int $attempt = 0;
    public readonly string $run;

    public function __construct(
        private readonly string $taskQueue,
    ) {
        $this->run = Uuid::v4()->toRfc4122();
    }

    public function add(string $activity, mixed ...$arguments): void
    {
        $this->addWithHeader(null, $activity, ...$arguments);
    }

    /**
     * Adds the last task once more, as Temporal hands out another attempt of an activity whose answer it did not get.
     */
    public function repeat(): void
    {
        [$activity, $arguments, $header] = $this->last ?? throw new LogicException('There is no task to repeat.');
        ++$this->attempt;
        $this->push($activity, $arguments, $header);
    }

    /**
     * Runs the tasks added so far in the worker of the kernel, one after the other in this process.
     */
    public function runIn(ContainerInterface $container): void
    {
        $container->get('temporal.runtime');
        $factory = $container->get('temporal.worker_factory');
        Assert::assertInstanceOf(WorkerFactory::class, $factory);
        $factory->run($this);
    }

    /**
     * Adds a task of a workflow that was started in the trace of $traceparent.
     */
    public function addInTrace(string $traceparent, string $activity, mixed ...$arguments): void
    {
        $this->addWithHeader(self::header([TraceHeader::NAME => ['traceparent' => $traceparent]]), $activity, ...$arguments);
    }

    /**
     * Adds a task of a workflow that was started for a tenant in the trace of $traceparent.
     */
    public function addForTenant(string $tenantId, string $traceparent, string $activity, mixed ...$arguments): void
    {
        $this->addWithHeader(self::header([TraceHeader::NAME => ['traceparent' => $traceparent], TenantHeader::NAME => $tenantId]), $activity, ...$arguments);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function header(array $fields): Header
    {
        return new Header(['fields' => array_map(
            static fn(mixed $value): Payload => new Payload(['metadata' => ['encoding' => 'json/plain'], 'data' => json_encode($value, \JSON_THROW_ON_ERROR)]),
            $fields,
        )]);
    }

    private function addWithHeader(?Header $header, string $activity, mixed ...$arguments): void
    {
        ++$this->number;
        $this->attempt = 1;
        $this->last = [$activity, array_values($arguments), $header];
        $this->push(...$this->last);
    }

    /**
     * @param list<mixed> $arguments
     */
    private function push(string $activity, array $arguments, ?Header $header): void
    {
        $time = new \DateTimeImmutable()->format(\DATE_RFC3339);
        $payloads = array_map(
            static fn(mixed $argument): Payload => new Payload(['metadata' => ['encoding' => 'json/plain'], 'data' => json_encode($argument, \JSON_THROW_ON_ERROR)]),
            $arguments,
        );
        $command = [
            'id' => count($this->tasks) + 1,
            'command' => 'InvokeActivity',
            'options' => ['info' => [
                'TaskToken' => base64_encode(sprintf('task-%d-%d', $this->number, $this->attempt)),
                'WorkflowType' => ['Name' => 'test'],
                'WorkflowNamespace' => 'test',
                'WorkflowExecution' => ['ID' => 'test', 'RunID' => $this->run],
                'ActivityID' => (string) $this->number,
                'ActivityType' => ['Name' => $activity],
                'TaskQueue' => $this->taskQueue,
                'HeartbeatTimeout' => 0,
                'ScheduledTime' => $time,
                'StartedTime' => $time,
                'Deadline' => $time,
                'Attempt' => $this->attempt,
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
            $command = self::command($answer);
            $failure = self::failure($command);
            if (null !== $failure) {
                return $failure->getMessage();
            }
            if (!is_string($command['payloads'] ?? null)) {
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

    /**
     * The failure of each task in order, by which the retry policy of an activity tells what is retried, with everything
     * the history keeps of it; null for a task that succeeded.
     *
     * @return list<array{type: string, history: string}|null>
     */
    public function failures(): array
    {
        return array_map(static function (string $answer): ?array {
            $failure = self::failure(self::command($answer));

            return null === $failure ? null : ['type' => (string) $failure->getApplicationFailureInfo()?->getType(), 'history' => $failure->serializeToJsonString()];
        }, $this->answers);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function command(string $answer): array
    {
        $commands = json_decode($answer, true, flags: \JSON_THROW_ON_ERROR);
        $command = is_array($commands) ? $commands[0] ?? null : null;

        return is_array($command) ? $command : [];
    }

    /**
     * @param array<array-key, mixed> $command
     */
    private static function failure(array $command): ?Failure
    {
        if (!is_string($command['failure'] ?? null)) {
            return null;
        }
        $failure = new Failure();
        $failure->mergeFromString((string) base64_decode($command['failure'], true));

        return $failure;
    }
}
