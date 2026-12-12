<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Integration\Example\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Skeleton\Example\Domain\Entity\Example;
use GardenManager\Skeleton\Example\Domain\Exception\ExampleNotFound;
use GardenManager\Skeleton\Example\Infrastructure\Persistence\DoctrineExampleRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

/**
 * Each test runs in a tenant transaction that it rolls back.
 */
#[CoversClass(DoctrineExampleRepository::class)]
final class DoctrineExampleRepositoryTest extends KernelTestCase
{
    protected function setUp(): void
    {
        $this->transaction()->begin();
    }

    protected function tearDown(): void
    {
        $this->transaction()->rollBack();
        parent::tearDown();
    }

    public function testStoresAnExampleAndFindsItInItsTenant(): void
    {
        $example = new Example(new Ulid(), new Ulid(), 'Rose bed');
        $this->repository()->add($example);
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        $found = $this->repository()->get($example->tenantId(), $example->id());

        self::assertSame('Rose bed', $found->name());
        self::assertTrue($found->id()->equals($example->id()));
    }

    public function testDoesNotFindTheExampleInAnotherTenant(): void
    {
        $example = new Example(new Ulid(), new Ulid(), 'Rose bed');
        $this->repository()->add($example);
        $this->entityManager()->flush();

        $this->expectException(ExampleNotFound::class);
        $this->repository()->get(new Ulid(), $example->id());
    }

    private function repository(): DoctrineExampleRepository
    {
        return new DoctrineExampleRepository($this->entityManager());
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
