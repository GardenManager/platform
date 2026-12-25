<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tests\Fixture\Workflow\ActivityTasks;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Runs the steps of identity of the deletion that a command asked for in the worker of the kernel, as Provisioning does. The
 * step of audit is that of its own service, and make test-tenant-lifecycle runs the workflow.
 */
final class Deletion
{
    public const string DELETION = 'tenant-deletion';

    /**
     * @return int how many batches of data went
     */
    public static function complete(ContainerInterface $container, Ulid $tenantId): int
    {
        $start = self::start($container, $tenantId);
        Assert::assertSame([true], self::step($container, $start, 'delete-access'));
        $batches = 0;
        do {
            $progress = self::step($container, $start, 'remove-data');
            ++$batches;
        } while (['more'] === $progress);
        Assert::assertSame(['done'], $progress);
        Assert::assertSame([true], self::step($container, $start, 'remove-tenant'));
        Assert::assertSame([(string) $tenantId], self::step($container, $start, 'remove-organization'));

        return $batches;
    }

    /**
     * @return array{array{string, string, string, string}, string} the tenant, its organization, the user and the run, and the
     *                                                              traceparent
     */
    public static function start(ContainerInterface $container, Ulid $tenantId): array
    {
        [$input, $traceparent] = Provisioning::input($container, $tenantId, self::DELETION);
        Assert::assertCount(4, $input);

        return [[$input[0], $input[1], $input[2], $input[3]], $traceparent];
    }

    /**
     * @param array{array{string, string, string, string}, string} $start the arguments and the traceparent of the start of a deletion
     *
     * @return list<mixed> what each attempt of the step answered
     */
    public static function step(ContainerInterface $container, array $start, string $step, bool $repeated = false): array
    {
        [[$tenantId, $organizationId, $userId, $run], $traceparent] = $start;
        $resetter = $container->get('services_resetter');
        Assert::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();
        $tasks = new ActivityTasks('identity');
        $tasks->addInTrace($traceparent, self::DELETION . '.' . $step, ...('remove-organization' === $step ? [$tenantId, $organizationId, $userId] : [$tenantId, $userId, $run]));
        $tasks->runIn($container);
        if ($repeated) {
            $tasks->repeat();
            $tasks->runIn($container);
        }
        Assert::assertSame(array_fill(0, count($tasks->failures()), null), $tasks->failures());

        return $tasks->results();
    }
}
