<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Unit\Console;

use GardenManager\Platform\Persistence\Console\CommandsOutsideTransaction;
use GardenManager\Platform\Persistence\Dbal\TransactionGuard;
use GardenManager\Platform\Persistence\PlatformPersistenceBundle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

#[CoversClass(CommandsOutsideTransaction::class)]
#[CoversClass(TransactionGuard::class)]
final class CommandsOutsideTransactionTest extends TestCase
{
    #[TestWith(['doctrine:migrations:migrate', 'The command "doctrine:migrations:migrate" (Migrates as the owner role and manages its own transactions.)'])]
    #[TestWith(['doctrine:schema:drop', 'The command "doctrine:schema:drop" (Reads and changes the schema as the owner role.)'])]
    #[TestWith(['doctrine:database:create', 'The command "doctrine:database:create" (Creates and drops databases, which no transaction can.)'])]
    #[TestWith(['app:purge', 'The command "app:purge" (A job of its own.)'])]
    public function testAListedCommandLiftsTheGuard(string $command, string $exemption): void
    {
        $guard = $this->guardAfter($command);

        self::assertFalse($guard->refusesStatementsOutsideTransactions());
        self::assertSame($exemption, $guard->exemption());
    }

    #[TestWith(['doctrine:mapping:info'])]
    #[TestWith(['app:purge-all'])]
    #[TestWith(['messenger:consume'])]
    #[TestWith(['doctrine:migrations'])]
    public function testAnyOtherCommandKeepsTheGuard(string $command): void
    {
        $guard = $this->guardAfter($command);

        self::assertTrue($guard->refusesStatementsOutsideTransactions());
        self::assertNull($guard->exemption());
    }

    private function guardAfter(string $command): TransactionGuard
    {
        $guard = new TransactionGuard();
        $listener = new CommandsOutsideTransaction($guard, PlatformPersistenceBundle::SCHEMA_COMMANDS + ['app:purge' => 'A job of its own.']);
        $listener(new ConsoleCommandEvent(new Command($command), new ArrayInput([]), new NullOutput()));

        return $guard;
    }
}
