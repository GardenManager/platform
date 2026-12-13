<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The table of the idempotency keys through the tenant connection of the app role: a key belongs to the tenant of the
 * transaction that wrote it, or to none, and shows only there.
 */
#[CoversNothing]
final class IdempotencyKeyRowLevelSecurityTest extends KernelTestCase
{
    private string $principal;

    protected function setUp(): void
    {
        $this->principal = Uuid::v4()->toRfc4122();
    }

    public function testAKeyBelongsToTheTenantOfItsTransactionAndShowsOnlyThere(): void
    {
        $tenantA = new Ulid();
        $tenantB = new Ulid();
        $this->inTenant($tenantA, fn(): int|string => $this->insert('key-1'));

        self::assertSame([$tenantA->toRfc4122()], $this->inTenant($tenantA, fn(): array => $this->connection()->fetchFirstColumn('SELECT tenant_id FROM idempotency_key WHERE principal = ?', [$this->principal])));
        self::assertSame(0, $this->inTenant($tenantB, fn(): mixed => $this->keys()));
        self::assertSame(0, $this->inTenant(null, fn(): mixed => $this->keys()));
    }

    public function testAKeyWrittenOutsideAnyTenantHasNoTenantAndShowsOnlyOutside(): void
    {
        $this->inTenant(null, fn(): int|string => $this->insert('key-1'));

        self::assertSame([null], $this->inTenant(null, fn(): array => $this->connection()->fetchFirstColumn('SELECT tenant_id FROM idempotency_key WHERE principal = ?', [$this->principal])));
        self::assertSame(0, $this->inTenant(new Ulid(), fn(): mixed => $this->keys()));
    }

    public function testAKeyOfAPrincipalIsUniqueInsideATenantAndOutsideAnyTenant(): void
    {
        $tenant = new Ulid();
        $this->inTenant(null, fn(): int|string => $this->insert('key-1'));
        $this->inTenant($tenant, fn(): int|string => $this->insert('key-1'));

        foreach ([null, $tenant] as $scope) {
            try {
                $this->inTenant($scope, fn(): int|string => $this->insert('key-1'));
                self::fail('A second key-1 was stored.');
            } catch (UniqueConstraintViolationException) {
                self::assertSame(1, $this->inTenant($scope, fn(): mixed => $this->keys()));
            }
        }
    }

    public function testTheTableForcesItsPolicyOnEveryRole(): void
    {
        $policy = $this->inTenant(null, fn(): mixed => $this->connection()->fetchAssociative(<<<'SQL'
            SELECT c.relrowsecurity AS enabled, c.relforcerowsecurity AS forced, p.polname AS policy,
                   pg_get_expr(p.polqual, p.polrelid) AS using, pg_get_expr(p.polwithcheck, p.polrelid) AS check
            FROM pg_class c JOIN pg_policy p ON p.polrelid = c.oid
            WHERE c.relname = 'idempotency_key'
            SQL));
        $expression = "(NOT (tenant_id IS DISTINCT FROM (NULLIF(current_setting('app.tenant_id'::text, true), ''::text))::uuid))";

        self::assertSame(['enabled' => true, 'forced' => true, 'policy' => 'tenant_isolation', 'using' => $expression, 'check' => $expression], $policy);
    }

    public function testTheTableIsKeyedByASurrogateIdAndUniqueByTenantPrincipalAndKey(): void
    {
        $constraints = $this->inTenant(null, fn(): array => $this->connection()->fetchAllKeyValue(<<<'SQL'
            SELECT contype, pg_get_constraintdef(oid) FROM pg_constraint
            WHERE conrelid = 'idempotency_key'::regclass AND contype IN ('p', 'u')
            ORDER BY contype
            SQL));

        self::assertSame(['p' => 'PRIMARY KEY (id)', 'u' => 'UNIQUE NULLS NOT DISTINCT (tenant_id, principal, idempotency_key)'], $constraints);
    }

    private function insert(string $key): int|string
    {
        return $this->connection()->insert('idempotency_key', [
            'id' => new Ulid()->toRfc4122(),
            'principal' => $this->principal,
            'idempotency_key' => $key,
            'fingerprint' => str_repeat('0', 64),
            'created_at' => '2026-12-13 09:00:00+00',
        ]);
    }

    private function keys(): mixed
    {
        return $this->connection()->fetchOne('SELECT count(*) FROM idempotency_key WHERE principal = ?', [$this->principal]);
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function inTenant(?Ulid $tenant, callable $work): mixed
    {
        $context = self::getContainer()->get(TenantContext::class);
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantContext::class, $context);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        if (null !== $tenant) {
            $context->enter($tenant);
        }
        try {
            return $transaction->run($work);
        } finally {
            $context->reset();
        }
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
