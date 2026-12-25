<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Integration;

use GardenManager\Platform\Temporal\PlatformTemporalBundle;
use GardenManager\Platform\Temporal\Starter\WorkflowStarterCommand;
use GardenManager\Platform\Temporal\Tests\Fixture\StarterKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\LazyCommand;

#[CoversClass(PlatformTemporalBundle::class)]
final class PlatformTemporalBundleTest extends TestCase
{
    private const array ENVIRONMENT = ['TEMPORAL_ADDRESS' => 'temporal:7233', 'TEMPORAL_NAMESPACE' => 'garden-manager'];

    protected function setUp(): void
    {
        $_SERVER += self::ENVIRONMENT;
        $_SERVER['DATABASE_URL'] = getenv('PLATFORM_TEST_DATABASE_URL');
        $_SERVER['DATABASE_SYSTEM_URL'] = getenv('PLATFORM_TEST_SYSTEM_DATABASE_URL');
    }

    protected function tearDown(): void
    {
        foreach ([...array_keys(self::ENVIRONMENT), 'DATABASE_URL', 'DATABASE_SYSTEM_URL'] as $name) {
            unset($_SERVER[$name]);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheStarterIsALazyCommandThatNeedsNoGrpcToBeBuilt(bool $killBeforeConfirm): void
    {
        $kernel = new StarterKernel($killBeforeConfirm);
        try {
            $command = new Application($kernel)->find(WorkflowStarterCommand::NAME);

            self::assertInstanceOf(LazyCommand::class, $command);
            self::assertSame(WorkflowStarterCommand::DESCRIPTION, $command->getDescription());
            self::assertInstanceOf(WorkflowStarterCommand::class, $command->getCommand());
        } finally {
            $kernel->shutdown();
        }
    }
}
