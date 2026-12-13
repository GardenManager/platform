<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\User\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\User\Domain\Enum\Provisioning;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Identity\User\Infrastructure\Persistence\DoctrineUserRepository;
use GardenManager\Platform\Persistence\TenantTransaction;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

/**
 * Each test runs in a tenant transaction that it rolls back.
 */
#[CoversClass(DoctrineUserRepository::class)]
final class DoctrineUserRepositoryTest extends KernelTestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-11 09:00:00+00:00');
        $this->transaction()->begin();
    }

    protected function tearDown(): void
    {
        $this->transaction()->rollBack();
        parent::tearDown();
    }

    public function testTheFirstProvisioningCreatesTheRecord(): void
    {
        $id = Uuid::v4();

        self::assertSame(Provisioning::Created, $this->repository()->provision($id, 'Alice Example', 'alice@example.com'));

        $this->entityManager()->clear();
        $user = $this->repository()->get($id);
        self::assertTrue($id->equals($user->principalId()));
        self::assertSame('Alice Example', $user->displayName());
        self::assertSame('alice@example.com', $user->email());
        self::assertEquals($this->clock->now(), $user->createdAt());
        self::assertEquals($this->clock->now(), $user->updatedAt());
    }

    public function testTheSameProfileWritesNothing(): void
    {
        $id = Uuid::v4();
        $this->repository()->provision($id, 'Alice Example', null);
        $created = $this->clock->now();
        $this->clock->sleep(60);

        self::assertSame(Provisioning::Unchanged, $this->repository()->provision($id, 'Alice Example', null));

        $this->entityManager()->clear();
        self::assertEquals($created, $this->repository()->get($id)->updatedAt());
    }

    public function testAChangedProfileRefreshesTheRecord(): void
    {
        $id = Uuid::v4();
        $this->repository()->provision($id, 'Alice Example', 'alice@example.com');
        $created = $this->clock->now();
        $this->clock->sleep(60);

        self::assertSame(Provisioning::Refreshed, $this->repository()->provision($id, 'Alice Renamed', null));

        $this->entityManager()->clear();
        $user = $this->repository()->get($id);
        self::assertSame('Alice Renamed', $user->displayName());
        self::assertNull($user->email());
        self::assertEquals($created, $user->createdAt());
        self::assertEquals($this->clock->now(), $user->updatedAt());
    }


    public function testAPrincipalWithoutARecordIsNotFound(): void
    {
        $this->expectException(UserNotFound::class);

        $this->repository()->get(Uuid::v4());
    }

    private function repository(): DoctrineUserRepository
    {
        return new DoctrineUserRepository($this->entityManager(), $this->clock);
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
