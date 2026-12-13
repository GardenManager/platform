<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Integration;

use GardenManager\Platform\Persistence\Console\CommandsOutsideTransaction;
use GardenManager\Platform\Persistence\Exception\StatementOutsideTransaction;
use GardenManager\Platform\Persistence\Tests\Fixture\TestKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[CoversClass(CommandsOutsideTransaction::class)]
final class CommandsOutsideTransactionTest extends TestCase
{
    private TestKernel $kernel;

    protected function setUp(): void
    {
        $this->kernel = new TestKernel();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAListedCommandRunsAStatementOutsideATransaction(): void
    {
        self::assertSame('reached', $this->runCommand(TestKernel::OUTSIDE_COMMAND));
    }

    public function testAnyOtherCommandIsRefusedAStatementOutsideATransaction(): void
    {
        $this->expectException(StatementOutsideTransaction::class);

        $this->runCommand(TestKernel::GUARDED_COMMAND);
    }

    /**
     * Runs the command after the event that the console dispatches before it.
     */
    private function runCommand(string $name): string
    {
        $command = new Application($this->kernel)->find($name);
        $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->dispatch(new ConsoleCommandEvent($command, new ArrayInput([]), new NullOutput()), ConsoleEvents::COMMAND);
        $tester = new CommandTester($command);
        $tester->execute([]);

        return $tester->getDisplay();
    }
}
