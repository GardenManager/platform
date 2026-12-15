<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Integration\Example\Infrastructure\Persistence;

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
 * Each test runs in a transaction of a new tenant that it rolls back.
 */
#[CoversClass(DoctrineExampleRepository::class)]
final class DoctrineExampleRepositoryTest extends KernelTestCase
{
    private Ulid $tenantId;

    protected function setUp(): void
    {
        $this->tenantId = new Ulid();
        $this->context()->enter($this->tenantId);
        $this->transaction()->begin();
    }

    protected function tearDown(): void
    {
        $this->transaction()->rollBack();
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
