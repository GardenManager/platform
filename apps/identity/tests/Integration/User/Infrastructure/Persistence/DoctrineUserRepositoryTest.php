<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Integration\User\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\User\Domain\Enum\Provisioning;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Identity\User\Infrastructure\Persistence\DoctrineUserRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(DoctrineUserRepository::class)]
final class DoctrineUserRepositoryTest extends KernelTestCase
{
    public function testTheFirstProvisioningCreatesTheRecord(): void
    {
        $id = Uuid::v4();

        self::assertSame(Provisioning::Created, $this->repository()->provision($id, 'Alice Example', 'alice@example.com'));

        $this->entityManager()->clear();
        $user = $this->repository()->get($id);
        self::assertTrue($id->equals($user->principalId()));
        self::assertSame('Alice Example', $user->displayName());
        self::assertSame('alice@example.com', $user->email());
        self::assertEquals($user->createdAt(), $user->updatedAt());
    }

    public function testTheSameProfileWritesNothing(): void
    {
        $id = Uuid::v4();
        $this->repository()->provision($id, 'Alice Example', null);

        self::assertSame(Provisioning::Unchanged, $this->repository()->provision($id, 'Alice Example', null));
    }

    public function testAChangedProfileRefreshesTheRecord(): void
    {
        $id = Uuid::v4();
        $this->repository()->provision($id, 'Alice Example', 'alice@example.com');

        self::assertSame(Provisioning::Refreshed, $this->repository()->provision($id, 'Alice Renamed', null));

        $this->entityManager()->clear();
        $user = $this->repository()->get($id);
        self::assertSame('Alice Renamed', $user->displayName());
        self::assertNull($user->email());
    }

    public function testAPrincipalWithoutARecordIsNotFound(): void
    {
        $this->expectException(UserNotFound::class);

        $this->repository()->get(Uuid::v4());
    }

    private function repository(): DoctrineUserRepository
    {
        return new DoctrineUserRepository($this->entityManager());
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
