<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Fixture;

use Closure;
use DateTimeImmutable;
use GardenManager\Platform\Temporal\Trace\TenantHeader;
use GardenManager\Platform\Temporal\Trace\TraceHeader;
use LogicException;
use Temporal\Api\Common\V1\Header;
use Temporal\Api\Common\V1\Payload;
use Temporal\Api\Common\V1\Payloads;
use Temporal\Api\Failure\V1\ApplicationFailureInfo;
use Temporal\Api\Failure\V1\CanceledFailureInfo;
use Temporal\Api\Failure\V1\Failure;
use Temporal\Worker\Transport\Command\Client\Request;
use Temporal\Worker\Transport\CommandBatch;
use Temporal\Worker\Transport\HostConnectionInterface;
use Throwable;

/**
 * Stands in for RoadRunner: hands a worker the tasks of one run of a workflow, in the JSON that the SDK reads without
 * RR_CODEC, and answers the activity it waits for.
 */
final class WorkflowTasks implements HostConnectionInterface
{
    public const string RUN_ID = '019b5a3e-6f0c-7a52-9d0f-3c1f6a0b7e11';
    public const string WORKFLOW_ID = 'traced/01MAP3JAMFH5BFRS1CY3KEY89T';
    public const string TASK_QUEUE = 'identity';

    /** @var list<Closure(): CommandBatch> */
    private array $tasks = [];
    /** @var list<Throwable> */
    public array $errors = [];
    private bool $breaks = false;
    /** @var Closure(): void|null called between two tasks and after the last */
    public ?Closure $between = null;
    /** @var Closure(): void|null called with each answer of the worker */
    public ?Closure $answered = null;
    /** @var list<array<array-key, mixed>> every command of the worker */
    public array $commands = [];

    public function __construct()
    {
        // The SDK counts from the time in microseconds, which its JSON does not take back.
        Request::resetLastId(9000); // @phpstan-ignore staticMethod.internal
    }

    /**
     * Starts the run of a workflow, in the trace of $traceparent and for $tenantId unless they are null.
     */
    public function start(string $type, ?string $traceparent, ?string $tenantId, string $time, bool $replay = false): self
    {
        $fields = [];
        if (null !== $traceparent) {
            $fields[TraceHeader::NAME] = self::payload(['traceparent' => $traceparent]);
        }
        if (null !== $tenantId) {
            $fields[TenantHeader::NAME] = self::payload($tenantId);
        }
        $this->tasks[] = static fn(): CommandBatch => self::batch($time, $replay, [
            'id' => 1,
            'command' => 'StartWorkflow',
            'runId' => self::RUN_ID,
            'options' => ['info' => [
                'WorkflowExecution' => ['ID' => self::WORKFLOW_ID, 'RunID' => self::RUN_ID],
                'WorkflowType' => ['Name' => $type],
                'TaskQueueName' => self::TASK_QUEUE,
                'Namespace' => 'test',
                'Attempt' => 1,
            ]],
            'header' => base64_encode(new Header(['fields' => $fields])->serializeToString()),
        ]);

        return $this;
    }

    /**
     * Completes the activity that the run waits for, and has the worker forget the run in the same task if asked to.
     */
    public function complete(string $time, bool $replay = false, bool $destroy = false): self
    {
        return $this->answer($time, $replay, $destroy, ['payloads' => base64_encode(new Payloads(['payloads' => [self::payload('done')]])->serializeToString())]);
    }

    /**
     * Completes the activity that the run waits for in a task whose next command the worker cannot read, so that the task
     * ends with an error, which $errors keeps.
     */
    public function completeAndBreak(string $time): self
    {
        $this->breaks = true;
        $this->complete($time);
        $complete = array_pop($this->tasks) ?? throw new LogicException('There is no task to break.');
        $this->tasks[] = static function () use ($complete): CommandBatch {
            $batch = $complete();

            return new CommandBatch(substr($batch->messages, 0, -1) . ',{"payloads":""}]', $batch->context);
        };

        return $this;
    }

    /**
     * Fails the activity that the run waits for, as cancelled or with a failure whose message holds a name.
     */
    public function fail(string $time, bool $cancelled = false): self
    {
        $failure = $cancelled
            ? new Failure(['message' => 'canceled', 'canceled_failure_info' => new CanceledFailureInfo()])
            : new Failure(['message' => 'No tenant of Jo Example.', 'application_failure_info' => new ApplicationFailureInfo(['type' => 'NoTenant', 'non_retryable' => true])]);

        return $this->answer($time, false, false, ['failure' => base64_encode($failure->serializeToString())]);
    }

    /**
     * The commands of the worker of one name, such as ExecuteActivity.
     *
     * @return list<array<array-key, mixed>>
     */
    public function commands(string $name): array
    {
        return array_values(array_filter($this->commands, static fn(array $command): bool => $name === ($command['command'] ?? null)));
    }

    /**
     * The decoded fields of the header of a command.
     *
     * @param array<array-key, mixed> $command
     *
     * @return array<string, mixed>
     */
    public static function header(array $command): array
    {
        if (!is_string($command['header'] ?? null)) {
            throw new LogicException('The command has no header.');
        }
        $header = new Header();
        $header->mergeFromString((string) base64_decode($command['header'], true));
        $fields = [];
        foreach ($header->getFields() as $name => $payload) {
            if (is_string($name) && $payload instanceof Payload) {
                $fields[$name] = json_decode($payload->getData(), true, flags: \JSON_THROW_ON_ERROR);
            }
        }

        return $fields;
    }

    public function waitBatch(): ?CommandBatch
    {
        if (null !== $this->between && [] !== $this->commands) {
            ($this->between)();
        }
        $task = array_shift($this->tasks);

        return null === $task ? null : $task();
    }

    public function send(string $frame): void
    {
        if (null !== $this->answered) {
            ($this->answered)();
        }
        $commands = json_decode($frame, true, flags: \JSON_THROW_ON_ERROR);
        foreach (is_array($commands) ? $commands : [] as $command) {
            if (is_array($command)) {
                $this->commands[] = $command;
            }
        }
    }

    public function error(Throwable $error): void
    {
        if (!$this->breaks) {
            throw $error;
        }
        $this->errors[] = $error;
    }

    /**
     * @param array<string, string> $answer
     */
    private function answer(string $time, bool $replay, bool $destroy, array $answer): self
    {
        $this->tasks[] = fn(): CommandBatch => self::batch(
            $time,
            $replay,
            ['id' => array_last($this->commands('ExecuteActivity'))['id'] ?? throw new LogicException('The run waits for no activity.')] + $answer,
            ...($destroy ? [['id' => 1, 'command' => 'DestroyWorkflow', 'runId' => self::RUN_ID]] : []),
        );

        return $this;
    }

    /**
     * @param array<string, mixed> ...$commands
     */
    private static function batch(string $time, bool $replay, array ...$commands): CommandBatch
    {
        return new CommandBatch(json_encode($commands, \JSON_THROW_ON_ERROR), [
            'taskQueue' => self::TASK_QUEUE,
            'tickTime' => new DateTimeImmutable($time)->format(\DATE_RFC3339),
            'replay' => $replay,
        ]);
    }

    private static function payload(mixed $value): Payload
    {
        return new Payload(['metadata' => ['encoding' => 'json/plain'], 'data' => json_encode($value, \JSON_THROW_ON_ERROR)]);
    }
}
