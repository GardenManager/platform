<?php

declare(strict_types=1);

namespace GardenManager\Notification\Tests\Integration\Inbox;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use GardenManager\Platform\Messaging\Consumer\DbalInboxRepository;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Uid\Ulid;

#[CoversNothing]
final class InboxTest extends KernelTestCase
{
    private const string TYPE = 'audit.sample.recorded.v1';
    private const string CELL_TYPE = 'identity.organization.created.v1';

    public function testAnEventIsClaimedOnceAndOnlyItsTenantSeesIt(): void
    {
        $tenant = new Ulid();
        $id = new Ulid();

        $claims = $this->inTenant($tenant, fn(): array => [$this->inbox()->claim($tenant, $id, self::TYPE), $this->inbox()->claim($tenant, $id, self::TYPE)]);

        self::assertSame([true, false], $claims);
        self::assertSame([[$id->toRfc4122(), self::TYPE]], $this->rows($tenant));
        self::assertSame([], $this->rows(new Ulid()));
    }

    public function testAFactOfTheCellIsClaimedOnceWithoutATenantAndOnlyOutsideEveryTenantSeesIt(): void
    {
        $id = new Ulid();

        $claims = $this->outsideTenants(fn(): array => [$this->inbox()->claimTenantLess($id, self::CELL_TYPE), $this->inbox()->claimTenantLess($id, self::CELL_TYPE)]);

        self::assertSame([true, false], $claims);
        $connection = $this->service(Connection::class);
        self::assertContains([null, $id->toRfc4122()], $this->outsideTenants(static fn(): array => $connection->fetchAllNumeric('SELECT tenant_id, id FROM inbox')));
        self::assertSame([], $this->rows(new Ulid()));
    }

    public function testATenantCannotClaimAFactOfTheCell(): void
    {
        $tenant = new Ulid();
        try {
            $this->inTenant($tenant, fn(): bool => $this->inbox()->claimTenantLess(new Ulid(), self::CELL_TYPE));
            self::fail('A tenant claimed a fact of the cell.');
        } catch (DriverException $exception) {
            self::assertSame('42501', $exception->getSQLState());
        }
        self::assertSame([], $this->rows($tenant));
    }

    public function testAClaimRollsBackWithItsTransaction(): void
    {
        $tenant = new Ulid();
        $id = new Ulid();
        $context = $this->service(TenantContext::class);
        $transaction = $this->service(TenantTransaction::class);
        $context->enter($tenant);
        $transaction->begin();
        try {
            self::assertTrue($this->inbox()->claim($tenant, $id, self::TYPE));
        } finally {
            $transaction->rollBack();
            $context->reset();
        }

        self::assertSame([], $this->rows($tenant));
        self::assertTrue($this->inTenant($tenant, fn(): bool => $this->inbox()->claim($tenant, $id, self::TYPE)));
    }

    public function testTheInboxOfAnotherTenantRefusesTheClaim(): void
    {
        $other = new Ulid();
        try {
            $this->inTenant(new Ulid(), fn(): bool => $this->inbox()->claim($other, new Ulid(), self::TYPE));
            self::fail('The inbox took an event of another tenant.');
        } catch (DriverException $exception) {
            self::assertSame('42501', $exception->getSQLState());
        }
        self::assertSame([], $this->rows($other));
    }

    public function testTheAppRoleCannotChangeOrDeleteAnInboxRow(): void
    {
        $tenant = new Ulid();
        $id = new Ulid();
        $this->inTenant($tenant, fn(): bool => $this->inbox()->claim($tenant, $id, self::TYPE));
        $connection = $this->service(Connection::class);
        $attempts = [
            'update' => static fn(): int|string => $connection->update('inbox', ['type' => 'audit.sample.changed.v1'], ['id' => $id->toRfc4122()]),
            'delete' => static fn(): int|string => $connection->delete('inbox', ['id' => $id->toRfc4122()]),
        ];
        foreach ($attempts as $name => $attempt) {
            try {
                $this->inTenant($tenant, $attempt);
                self::fail('The app role could ' . $name . ' an inbox row.');
            } catch (DriverException $exception) {
                self::assertSame('42501', $exception->getSQLState(), $name);
            }
        }
        self::assertSame([[$id->toRfc4122(), self::TYPE]], $this->rows($tenant));
    }

    private function inbox(): DbalInboxRepository
    {
        return new DbalInboxRepository($this->service(Connection::class), new NativeClock());
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function inTenant(Ulid $tenant, callable $work): mixed
    {
        $context = $this->service(TenantContext::class);
        $context->reset();
        $context->enter($tenant);
        try {
            return $this->service(TenantTransaction::class)->run($work);
        } finally {
            $context->reset();
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function outsideTenants(callable $work): mixed
    {
        $context = $this->service(TenantContext::class);
        $context->reset();
        $context->enterTenantLess('The inbox test', 'It claims the facts of the cell.');
        try {
            return $this->service(TenantTransaction::class)->run($work);
        } finally {
            $context->reset();
        }
    }

    /**
     * @return list<list<mixed>>
     */
    private function rows(Ulid $tenant): array
    {
        $connection = $this->service(Connection::class);

        return $this->inTenant($tenant, static fn(): array => $connection->fetchAllNumeric('SELECT id, type FROM inbox ORDER BY id'));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
