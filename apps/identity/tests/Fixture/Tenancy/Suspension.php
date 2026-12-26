<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tests\Fixture\Workflow\ActivityTasks;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Runs the steps of the suspension or the resumption that a command asked for in the worker of the kernel, as Provisioning
 * does. The order of the steps is that of the workflows, which make test-tenant-lifecycle runs.
 */
final class Suspension
{
    public const string SUSPENSION = 'tenant-suspension';
    public const string RESUMPTION = 'tenant-resumption';
    public const array STEPS = [
        self::SUSPENSION => ['delete-access', 'end'],
        self::RESUMPTION => ['restore-access', 'end'],
    ];

    /**
     * @param self::SUSPENSION|self::RESUMPTION $type of the last start that a command stored
     *
     * @return list<mixed> what each step answered
     */
    public static function complete(ContainerInterface $container, Ulid $tenantId, string $type): array
    {
        return self::run($container, Provisioning::start($container, $tenantId, $type), $type);
    }

    /**
     * @param array{array{string, string, string}, string} $start the arguments and the traceparent of a start
     * @param self::SUSPENSION|self::RESUMPTION            $type
     *
     * @return list<mixed> what each step answered
     */
    public static function run(ContainerInterface $container, array $start, string $type): array
    {
        $resetter = $container->get('services_resetter');
        Assert::assertInstanceOf(ResetInterface::class, $resetter);
        [$input, $traceparent] = $start;
        $resetter->reset();
        $tasks = new ActivityTasks('identity');
        foreach (self::STEPS[$type] as $step) {
            $tasks->addInTrace($traceparent, $type . '.' . $step, ...$input);
        }
        $tasks->runIn($container);
        Assert::assertSame(array_fill(0, count(self::STEPS[$type]), null), $tasks->failures());

        return $tasks->results();
    }
}
