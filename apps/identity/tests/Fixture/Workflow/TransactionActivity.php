<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use RuntimeException;
use Symfony\Component\Uid\Ulid;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

/**
 * Probes what an activity finds on the tenant connection after the one before it. Test environment only.
 */
#[ActivityInterface(prefix: 'transaction.')]
final readonly class TransactionActivity
{
    private const string SETTINGS = "SELECT current_setting('app.tenant_id', true) AS tenant, pg_backend_pid() AS backend";

    public function __construct(
        private TenantContext $tenants,
        private TenantTransaction $transaction,
        private Connection $connection,
    ) {}

    /**
     * Works in a transaction of the tenant.
     *
     * @return array<string, mixed> what the activity found, its app.tenant_id as tenant, and its backend
     */
    #[ActivityMethod(name: 'settings')]
    public function settings(string $tenantId): array
    {
        $found = ['tenant' => $this->tenants->current()?->toBase32(), 'open' => $this->transaction->isOpen()];
        $this->tenants->enter(Ulid::fromString($tenantId));

        return $this->transaction->run(function () use ($found): array {
            $settings = $this->connection->fetchAssociative(self::SETTINGS);

            return ['found' => $found] + (false === $settings ? [] : $settings);
        });
    }

    /**
     * Enters the tenant and returns with a transaction open, or fails with it when asked to.
     */
    #[ActivityMethod(name: 'leave-open')]
    public function leaveOpen(string $tenantId, bool $fail): void
    {
        $this->tenants->enter(Ulid::fromString($tenantId));
        $this->transaction->begin();
        $this->connection->fetchAssociative(self::SETTINGS);
        if ($fail) {
            throw new RuntimeException('The activity fails with its transaction open.');
        }
    }

    /**
     * Ends its own database session and fails.
     */
    #[ActivityMethod(name: 'lose-connection')]
    public function loseConnection(string $tenantId): void
    {
        $this->tenants->enter(Ulid::fromString($tenantId));
        $this->transaction->run(fn() => $this->connection->fetchOne('SELECT pg_terminate_backend(pg_backend_pid())'));
    }
}
