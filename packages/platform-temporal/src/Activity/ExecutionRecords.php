<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Activity;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Types\Types;
use LogicException;
use Psr\Log\LoggerInterface;
use stdClass;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Ulid;
use Temporal\Activity\ActivityInfo;
use Temporal\Api\Common\V1\Payload;
use Temporal\DataConverter\DataConverterInterface;
use Temporal\DataConverter\Type;

/**
 * The activities that did their work, in the table activity_execution of the service, each with the result it had. The
 * run of the workflow and the id of the activity in it are the key: every attempt of Temporal has the same one, and a
 * call the workflow makes again has another.
 */
final readonly class ExecutionRecords
{
    public const string TABLE = 'activity_execution';

    private const string LOCK_NOT_AVAILABLE = '55P03';

    /**
     * @param int $lockTimeout the milliseconds an attempt waits for another attempt that is still at work
     */
    public function __construct(
        private Connection $connection,
        private DataConverterInterface $converter,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private int $lockTimeout = 5000,
    ) {}

    /**
     * Does the work of the activity and records its result in the open transaction, or returns the result that an
     * earlier attempt recorded and does nothing.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     *
     * @throws ActivityInProgress when another attempt does not end within the lock timeout
     */
    public function once(Ulid $tenantId, ActivityInfo $activity, Closure $work): mixed
    {
        $run = $activity->workflowExecution?->getRunID();
        if (null === $run) {
            throw new LogicException('An activity that belongs to no run of a workflow has no key.');
        }
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('An activity is recorded in the transaction of its work, and none is open.');
        }
        $this->lock($run, $activity);
        $recorded = $this->find($tenantId, $run, $activity->id);
        if (null !== $recorded) {
            $this->logger->info('The step {step} of the workflow {workflow_id} did its work before; attempt {attempt} returns the recorded result.', [
                'step' => $activity->type->name,
                'workflow_id' => $activity->workflowExecution?->getID(),
                'attempt' => $activity->attempt,
            ]);
            /** @var T $result */
            $result = $this->decode($recorded);

            return $result;
        }

        $result = $work();
        $this->connection->insert(self::TABLE, [
            'tenant_id' => $tenantId->toRfc4122(),
            'id' => new Ulid()->toRfc4122(),
            'workflow_id' => $activity->workflowExecution?->getID(),
            'run_id' => $run,
            'activity_id' => $activity->id,
            'activity_type' => $activity->type->name,
            'result' => $this->encode($result),
            'recorded_at' => $this->clock->now(),
        ], ['recorded_at' => Types::DATETIMETZ_IMMUTABLE]);

        return $result;
    }

    /**
     * Lets one attempt work at a time, until its transaction ends.
     */
    private function lock(string $run, ActivityInfo $activity): void
    {
        $before = $this->connection->createQueryBuilder()->select("current_setting('lock_timeout')")->fetchOne();
        $this->setLockTimeout((string) $this->lockTimeout);
        try {
            $this->connection->createQueryBuilder()
                ->select('pg_advisory_xact_lock(hashtextextended(:execution, 0))')
                ->setParameter('execution', $run . '/' . $activity->id)
                ->fetchOne();
        } catch (DriverException $exception) {
            throw self::LOCK_NOT_AVAILABLE === $exception->getSQLState() ? ActivityInProgress::of($activity->type->name, $exception) : $exception;
        }
        $this->setLockTimeout(is_string($before) ? $before : '0');
    }

    private function setLockTimeout(string $timeout): void
    {
        $this->connection->createQueryBuilder()
            ->select("set_config('lock_timeout', :timeout, true)")
            ->setParameter('timeout', $timeout)
            ->fetchOne();
    }

    private function find(Ulid $tenantId, string $run, string $activityId): ?string
    {
        $query = $this->connection->createQueryBuilder();
        $result = $query
            ->select('result')
            ->from(self::TABLE)
            ->where(
                $query->expr()->eq('tenant_id', ':tenant'),
                $query->expr()->eq('run_id', ':run'),
                $query->expr()->eq('activity_id', ':activity'),
            )
            ->setParameter('tenant', $tenantId->toRfc4122())
            ->setParameter('run', $run)
            ->setParameter('activity', $activityId)
            ->fetchOne();

        return is_string($result) ? $result : null;
    }

    /**
     * The payload that the history gets for the result, as JSON.
     */
    private function encode(mixed $result): string
    {
        $payload = $this->converter->toPayload($result);

        $data = $payload->getData();

        // The converter of the SDK for null writes no JSON.
        return json_encode(['metadata' => iterator_to_array($payload->getMetadata()), 'data' => '' === $data ? null : json_decode($data, flags: \JSON_THROW_ON_ERROR)], \JSON_THROW_ON_ERROR);
    }

    private function decode(string $recorded): mixed
    {
        $payload = json_decode($recorded, flags: \JSON_THROW_ON_ERROR);
        if (!$payload instanceof stdClass || !($payload->metadata ?? null) instanceof stdClass) {
            throw new LogicException('The recorded result of an activity is no payload.');
        }

        return $this->converter->fromPayload(
            new Payload(['metadata' => (array) $payload->metadata, 'data' => json_encode($payload->data ?? null, \JSON_THROW_ON_ERROR)]),
            Type::create(Type::TYPE_ANY),
        );
    }
}
