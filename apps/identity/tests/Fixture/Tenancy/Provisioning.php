<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tests\Fixture\Workflow\ActivityTasks;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Runs the steps of the provisioning that a command asked for in the worker of the kernel, with the input and in the trace
 * of the stored start. The order of the steps is that of TenantProvisioningWorkflow, which
 * make test-tenant-provisioning runs.
 */
final class Provisioning
{
    public const array STEPS = ['create-owner', 'grant-access', 'create-default-roles', 'grant-access', 'activate'];

    public static function complete(ContainerInterface $container, Ulid $tenantId): void
    {
        $resetter = $container->get('services_resetter');
        Assert::assertInstanceOf(ResetInterface::class, $resetter);
        [$input, $traceparent] = self::start($container, $tenantId);
        $resetter->reset();
        $tasks = new ActivityTasks('identity');
        foreach (self::STEPS as $step) {
            $tasks->addInTrace($traceparent, 'tenant-provisioning.' . $step, ...$input);
        }
        $tasks->runIn($container);
        Assert::assertSame(array_fill(0, count(self::STEPS), null), $tasks->failures());
    }

    /**
     * The arguments and the trace of the last start that a command stored for the tenant, which is one of the type.
     *
     * @return array{array{string, string, string}, string} the tenant, the user whom the workflow works for and the run, and
     *                                                      the traceparent
     */
    public static function start(ContainerInterface $container, Ulid $tenantId, string $type = 'tenant-provisioning'): array
    {
        [$input, $traceparent] = self::input($container, $tenantId, $type);
        Assert::assertCount(3, $input);

        return [[$input[0], $input[1], $input[2]], $traceparent];
    }

    /**
     * @return array{list<string>, string} the arguments and the traceparent of the last start, which is one of the type
     */
    public static function input(ContainerInterface $container, Ulid $tenantId, string $type): array
    {
        $context = $container->get(TenantContext::class);
        $transaction = $container->get(TenantTransaction::class);
        $connection = $container->get('doctrine.dbal.default_connection');
        Assert::assertInstanceOf(TenantContext::class, $context);
        Assert::assertInstanceOf(TenantTransaction::class, $transaction);
        Assert::assertInstanceOf(Connection::class, $connection);
        $context->reset();
        $context->enter($tenantId);
        try {
            $row = $transaction->run(static fn(): array|false => $connection->createQueryBuilder()
                ->select('workflow_type', 'input', 'traceparent')
                ->from('workflow_start')
                ->orderBy('position', 'DESC')
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchAssociative());
        } finally {
            $context->reset();
        }
        Assert::assertIsArray($row, sprintf('No command asked for the %s of tenant %s.', $type, $tenantId));
        Assert::assertSame($type, $row['workflow_type'] ?? null);
        Assert::assertIsString($row['input'] ?? null);
        Assert::assertIsString($row['traceparent'] ?? null);
        $input = json_decode($row['input'], true, flags: JSON_THROW_ON_ERROR);
        Assert::assertIsArray($input);
        Assert::assertContainsOnlyString($input);

        return [array_values($input), $row['traceparent']];
    }
}
