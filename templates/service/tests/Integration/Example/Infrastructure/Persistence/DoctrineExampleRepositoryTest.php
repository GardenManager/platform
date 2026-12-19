<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Integration\Example\Infrastructure\Persistence;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Platform\Audit\Testing\CommandFlush;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Skeleton\Example\Domain\Entity\Example;
use GardenManager\Skeleton\Example\Domain\Exception\ExampleNotFound;
use GardenManager\Skeleton\Example\Infrastructure\Persistence\DoctrineExampleRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * Each test runs in a transaction of a new tenant that it rolls back. An example of another tenant that a test needs is
 * committed beside it and deleted after the test.
 */
#[CoversClass(DoctrineExampleRepository::class)]
final class DoctrineExampleRepositoryTest extends KernelTestCase
{
    private const string PARENT_TENANT = 'example_parent_tenant';
    private const string PARENT = 'fk_6eec9b9f61780ec4727aca70';

    private Ulid $tenantId;

    /** @var list<array{Ulid, Ulid}> */
    private array $elsewhere = [];

    protected function setUp(): void
    {
        $this->tenantId = new Ulid();
        $this->context()->enter($this->tenantId);
        $this->transaction()->begin();
    }

    protected function tearDown(): void
    {
        $this->transaction()->rollBack();
        foreach ($this->elsewhere as [$tenantId, $id]) {
            $this->inTenant($tenantId, fn(): int|string => $this->connection()->delete('example', [
                'tenant_id' => $tenantId->toRfc4122(), 'id' => $id->toRfc4122(),
            ]));
        }
        $this->context()->reset();
        parent::tearDown();
    }

    public function testStoresAnExampleAndFindsItInItsTenant(): void
    {
        $example = new Example($this->tenantId, new Ulid(), 'Rose bed');
        $this->repository()->add($example);
        CommandFlush::run(self::getContainer());
        $this->entityManager()->clear();

        $found = $this->repository()->get($example->tenantId(), $example->id());

        self::assertSame('Rose bed', $found->name());
        self::assertTrue($found->id()->equals($example->id()));
    }

    public function testDoesNotFindTheExampleInAnotherTenant(): void
    {
        $example = new Example($this->tenantId, new Ulid(), 'Rose bed');
        $this->repository()->add($example);
        CommandFlush::run(self::getContainer());

        $this->expectException(ExampleNotFound::class);
        $this->repository()->get(new Ulid(), $example->id());
    }

    private function repository(): DoctrineExampleRepository
    {
        return new DoctrineExampleRepository($this->entityManager());
    }

    public function testRefusesAnExampleOfAnotherTenant(): void
    {
        $this->repository()->add(new Example(new Ulid(), new Ulid(), 'Rose bed'));

        $this->expectExceptionMessageIsOrContains('new row violates row-level security policy for table "example"');
        CommandFlush::run(self::getContainer());
    }

    public function testAnExampleHasAParentOfItsTenantOnlyWhileOneIsSet(): void
    {
        $garden = new Example($this->tenantId, new Ulid(), 'Garden');
        $bed = new Example($this->tenantId, new Ulid(), 'Rose bed');
        $border = new Example($this->tenantId, new Ulid(), 'Border');
        $border->changeParent($garden);
        foreach ([$garden, $bed, $border] as $example) {
            $this->repository()->add($example);
        }
        CommandFlush::run(self::getContainer());
        $this->entityManager()->clear();
        self::assertNull($this->stored($bed)->parent());
        self::assertSame('Garden', $this->stored($border)->parent()?->name());

        $this->stored($bed)->changeParent($this->stored($garden));
        CommandFlush::run(self::getContainer());
        $this->entityManager()->clear();
        self::assertTrue($this->stored($bed)->parent()?->id()->equals($garden->id()));

        $this->stored($bed)->changeParent(null);
        CommandFlush::run(self::getContainer());
        $this->entityManager()->clear();
        self::assertNull($this->stored($bed)->parent());
    }

    public function testTheDatabaseRefusesAParentOfAnotherTenantAsTheAppRole(): void
    {
        [$elsewhere, $other] = $this->exampleOfAnotherTenant();
        $bed = new Example($this->tenantId, new Ulid(), 'Rose bed');
        $this->repository()->add($bed);
        CommandFlush::run(self::getContainer());
        $row = ['tenant_id' => $this->tenantId->toRfc4122(), 'id' => $bed->id()->toRfc4122()];

        self::assertSame('skeleton_app', $this->connection()->fetchOne('SELECT current_user'));
        $this->assertRefused(self::PARENT_TENANT, static fn(Connection $connection): int|string => $connection->insert('example', [
            'tenant_id' => $row['tenant_id'], 'id' => new Ulid()->toRfc4122(), 'name' => 'Border',
            'parent_tenant_id' => $elsewhere->toRfc4122(), 'parent_id' => $other->toRfc4122(),
        ]));
        foreach ([
            self::PARENT_TENANT => [$elsewhere, $other],
            self::PARENT => [$this->tenantId, $other],
        ] as $constraint => [$parentTenant, $parentId]) {
            $this->assertRefused($constraint, static fn(Connection $connection): int|string => $connection->update('example', [
                'parent_tenant_id' => $parentTenant->toRfc4122(), 'parent_id' => $parentId->toRfc4122(),
            ], $row));
        }
        foreach ([['parent_tenant_id' => null, 'parent_id' => $other->toRfc4122()], ['parent_tenant_id' => $row['tenant_id'], 'parent_id' => null]] as $half) {
            $this->assertRefused(self::PARENT, static fn(Connection $connection): int|string => $connection->update('example', $half, $row));
        }
    }

    public function testTheAuditRefusesAParentOfAnotherTenantAtTheFlush(): void
    {
        [$elsewhere, $other] = $this->exampleOfAnotherTenant();
        $bed = new Example($this->tenantId, new Ulid(), 'Rose bed');
        $bed->changeParent($this->entityManager()->getReference(Example::class, ['tenantId' => $elsewhere, 'id' => $other]));
        $this->repository()->add($bed);

        $this->expectExceptionMessageIsOrContains(Example::class . '::$parent refers to another tenant.');
        CommandFlush::run(self::getContainer());
    }

    private function stored(Example $example): Example
    {
        return $this->repository()->get($example->tenantId(), $example->id());
    }

    /**
     * An example committed in a tenant of its own, without the audit, between the transactions of the test.
     *
     * @return array{Ulid, Ulid}
     */
    private function exampleOfAnotherTenant(): array
    {
        [$tenantId, $id] = [new Ulid(), new Ulid()];
        $this->transaction()->rollBack();
        try {
            $this->inTenant($tenantId, fn(): int|string => $this->connection()->insert('example', [
                'tenant_id' => $tenantId->toRfc4122(), 'id' => $id->toRfc4122(), 'name' => 'Elsewhere',
            ]));
            $this->elsewhere[] = [$tenantId, $id];
        } finally {
            $this->context()->reset();
            $this->context()->enter($this->tenantId);
            $this->transaction()->begin();
        }

        return [$tenantId, $id];
    }

    /**
     * @param Closure(): (int|string) $work
     */
    private function inTenant(Ulid $tenantId, Closure $work): void
    {
        $this->context()->reset();
        $this->context()->enter($tenantId);
        $this->transaction()->run($work);
    }

    /**
     * @param Closure(Connection): (int|string) $statement
     */
    private function assertRefused(string $constraint, Closure $statement): void
    {
        try {
            $this->connection()->transactional($statement);
        } catch (DriverException $refusal) {
            self::assertStringContainsString(sprintf('constraint "%s"', $constraint), $refusal->getMessage());

            return;
        }
        self::fail(sprintf('The database did not refuse the row with %s.', $constraint));
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private function context(): TenantContext
    {
        $context = self::getContainer()->get(TenantContext::class);
        self::assertInstanceOf(TenantContext::class, $context);

        return $context;
    }

    private function transaction(): TenantTransaction
    {
        $transaction = self::getContainer()->get(TenantTransaction::class);
        self::assertInstanceOf(TenantTransaction::class, $transaction);

        return $transaction;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
