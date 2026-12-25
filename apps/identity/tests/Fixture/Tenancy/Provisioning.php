<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Infrastructure\Workflow\TenantProvisioningSteps;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Runs the steps of the provisioning that a command asked for as the worker runs them: with the input and in the trace of
 * the stored start, the services reset after each. The order of the steps is that of TenantProvisioningWorkflow, which
 * make test-tenant-provisioning runs.
 */
final class Provisioning
{
    public static function complete(ContainerInterface $container, Ulid $tenantId): void
    {
        $steps = $container->get(TenantProvisioningSteps::class);
        Assert::assertInstanceOf(TenantProvisioningSteps::class, $steps);
        [$input, $traceparent] = self::start($container, $tenantId);

        self::step($container, $traceparent, static fn(): bool => $steps->createOwner(...$input));
        self::step($container, $traceparent, static fn(): string => $steps->grantAccess(...$input));
        self::step($container, $traceparent, static fn(): string => $steps->createDefaultRoles(...$input));
        self::step($container, $traceparent, static fn(): string => $steps->grantAccess(...$input));
        self::step($container, $traceparent, static fn(): string => $steps->activate(...$input));
    }

    /**
     * Runs one step and resets the services, as the worker does after an activity.
     *
     * @template T
     *
     * @param callable(): T $step
     *
     * @return T
     */
    public static function step(ContainerInterface $container, string $traceparent, callable $step): mixed
    {
        $resetter = $container->get('services_resetter');
        Assert::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();
        $scope = TraceContextPropagator::getInstance()->extract(['traceparent' => $traceparent])->activate();
        try {
            return $step();
        } finally {
            $scope->detach();
            $resetter->reset();
        }
    }

    /**
     * The arguments and the trace of the last start that a command stored for the tenant.
     *
     * @return array{array{string, string, string}, string} the tenant, the founder and the run, and the traceparent
     */
    public static function start(ContainerInterface $container, Ulid $tenantId): array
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
        Assert::assertIsArray($row, sprintf('No command asked for the provisioning of tenant %s.', $tenantId));
        Assert::assertSame('tenant-provisioning', $row['workflow_type'] ?? null);
        Assert::assertIsString($row['input'] ?? null);
        Assert::assertIsString($row['traceparent'] ?? null);
        $input = json_decode($row['input'], true, flags: JSON_THROW_ON_ERROR);
        Assert::assertIsArray($input);
        Assert::assertCount(3, $input);
        Assert::assertIsString($input[0] ?? null);
        Assert::assertIsString($input[1] ?? null);
        Assert::assertIsString($input[2] ?? null);

        return [[$input[0], $input[1], $input[2]], $row['traceparent']];
    }
}
