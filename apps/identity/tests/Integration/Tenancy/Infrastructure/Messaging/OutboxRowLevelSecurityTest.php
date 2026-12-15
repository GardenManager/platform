<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\Tenancy\Infrastructure\Messaging;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * The outbox of identity through the tenant connection of the app role: an event of a tenant shows only in its tenant,
 * one of no tenant only outside every tenant; outside every tenant the app role may also insert the events of a tenant,
 * as the commands that create one do, but never read them back, and inside a tenant only the events of that tenant.
 */
#[CoversNothing]
final class OutboxRowLevelSecurityTest extends KernelTestCase
{
    public function testOutsideEveryTenantTheEventsOfATenantCanBeWrittenButShowOnlyInThatTenant(): void
    {
        $tenant = new Ulid();
        $aggregate = new Ulid();
        $this->inTenant(null, fn(): int|string => $this->insert($tenant, $aggregate));

        self::assertSame(1, $this->inTenant($tenant, fn(): int => $this->events($aggregate)));
        self::assertSame(0, $this->inTenant(null, fn(): int => $this->events($aggregate)));
        self::assertSame(0, $this->inTenant(new Ulid(), fn(): int => $this->events($aggregate)));
    }

    public function testAnEventOfNoTenantShowsOnlyOutsideEveryTenant(): void
    {
        $aggregate = new Ulid();
        $this->inTenant(null, fn(): int|string => $this->insert(null, $aggregate));

        self::assertSame(1, $this->inTenant(null, fn(): int => $this->events($aggregate)));
        self::assertSame(0, $this->inTenant(new Ulid(), fn(): int => $this->events($aggregate)));
    }

    public function testInsideATenantOnlyItsOwnEventsCanBeWritten(): void
    {
        $tenant = new Ulid();
        $aggregate = new Ulid();
        $this->inTenant($tenant, fn(): int|string => $this->insert($tenant, $aggregate));

        foreach (['another tenant' => new Ulid(), 'no tenant' => null] as $case => $other) {
            try {
                $this->inTenant($tenant, fn(): int|string => $this->insert($other, $aggregate));
                self::fail('A tenant wrote an event of ' . $case . '.');
            } catch (DriverException $exception) {
                self::assertSame('42501', $exception->getSQLState(), $case);
            }
        }
        self::assertSame(1, $this->inTenant($tenant, fn(): int => $this->events($aggregate)));
    }

    public function testTheAppRoleCannotChangeOrDeleteAnEvent(): void
    {
        $aggregate = new Ulid();
        $this->inTenant(null, fn(): int|string => $this->insert(null, $aggregate));
        $attempts = [
            'update' => fn(): int|string => $this->connection()->update('outbox', ['published_at' => '2026-12-15 12:00:00+00'], ['aggregateid' => $aggregate->toRfc4122()]),
            'delete' => fn(): int|string => $this->connection()->delete('outbox', ['aggregateid' => $aggregate->toRfc4122()]),
        ];
        foreach ($attempts as $name => $attempt) {
            try {
                $this->inTenant(null, $attempt);
                self::fail('The app role could ' . $name . ' an event.');
            } catch (DriverException $exception) {
                self::assertSame('42501', $exception->getSQLState(), $name);
            }
        }
    }

    public function testAnAggregateVersionOfNoTenantIsUniqueToo(): void
    {
        $aggregate = new Ulid();
        $this->inTenant(null, fn(): int|string => $this->insert(null, $aggregate));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->inTenant(null, fn(): int|string => $this->insert(null, $aggregate));
    }

    public function testThePoliciesOfTheTable(): void
    {
        $policies = $this->inTenant(null, fn(): array => $this->connection()->fetchAllAssociative(<<<'SQL'
            SELECT p.polname AS policy, p.polcmd AS command, pg_get_expr(p.polqual, p.polrelid) AS using,
                   pg_get_expr(p.polwithcheck, p.polrelid) AS check
            FROM pg_policy p WHERE p.polrelid = 'outbox'::regclass ORDER BY p.polname
            SQL));
        $isolation = "(NOT (tenant_id IS DISTINCT FROM (NULLIF(current_setting('app.tenant_id'::text, true), ''::text))::uuid))";

        self::assertSame([
            ['policy' => 'outbox_creation', 'command' => 'a', 'using' => null, 'check' => "(NULLIF(current_setting('app.tenant_id'::text, true), ''::text) IS NULL)"],
            ['policy' => 'tenant_isolation', 'command' => '*', 'using' => $isolation, 'check' => $isolation],
        ], $policies);
    }

    private function insert(?Ulid $tenant, Ulid $aggregate): int|string
    {
        return $this->connection()->insert('outbox', [
            'tenant_id' => $tenant?->toRfc4122(),
            'id' => new Ulid()->toRfc4122(),
            'aggregatetype' => 'sample',
            'aggregateid' => $aggregate->toRfc4122(),
            'aggregate_version' => 1,
            'type' => 'identity.sample.recorded.v1',
            'topic' => 'identity.events.v1',
            'payload' => '{}',
            'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'created_at' => '2026-12-15 12:00:00+00',
        ]);
    }

    /**
     * The events of the aggregate that the transaction sees.
     */
    private function events(Ulid $aggregate): int
    {
        $count = $this->connection()->fetchOne('SELECT count(*) FROM outbox WHERE aggregateid = ?', [$aggregate->toRfc4122()]);
        self::assertIsInt($count);

        return $count;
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
        $context->reset();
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
