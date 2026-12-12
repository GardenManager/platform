<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Dbal;

/**
 * Whether the tenant connection refuses statements outside a transaction: always, but in a process that a schema
 * tool, such as the migrations, runs, which manages its transactions itself.
 */
final class TransactionGuard
{
    private ?string $exemption = null;

    /**
     * @param string $subject what runs without the guard, such as 'The command "doctrine:migrations:migrate"'
     */
    public function exempt(string $subject, string $reason): void
    {
        $this->exemption = sprintf('%s (%s)', $subject, $reason);
    }

    public function refusesStatementsOutsideTransactions(): bool
    {
        return null === $this->exemption;
    }

    /**
     * What runs without the guard, and why, or null while it is on.
     */
    public function exemption(): ?string
    {
        return $this->exemption;
    }
}
