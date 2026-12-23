<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\User\Domain\Entity\User;
use GardenManager\Identity\User\Domain\Enum\Provisioning;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Identity\User\Domain\Persistence\UserRepository;
use LogicException;
use Psr\Clock\ClockInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineUserRepository implements UserRepository
{
    private const string TABLE = 'app_user';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {}

    public function provision(Uuid $principalId, ?string $displayName, ?string $email): Provisioning
    {
        $profile = $this->profile($principalId);
        if (null === $profile) {
            if ($this->insert($principalId, $displayName, $email)) {
                return Provisioning::Created;
            }

            $profile = $this->profile($principalId) ?? throw new LogicException(\sprintf('The record of principal %s vanished after a concurrent insert.', $principalId->toRfc4122()));
        }

        if (($profile['display_name'] ?? null) === $displayName && ($profile['email'] ?? null) === $email) {
            return Provisioning::Unchanged;
        }

        $this->update($principalId, $displayName, $email);

        return Provisioning::Refreshed;
    }

    public function get(Uuid $principalId): User
    {
        return $this->entityManager->find(User::class, $principalId) ?? throw UserNotFound::withPrincipalId($principalId);
    }

    public function ofIds(array $principalIds): array
    {
        /** @var list<User> */
        return $this->entityManager->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->where('u.principalId IN (:principalIds)')
            ->setParameter('principalIds', array_map(static fn(Uuid $id): string => $id->toRfc4122(), $principalIds), ArrayParameterType::STRING)
            ->orderBy('u.principalId')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function profile(Uuid $principalId): ?array
    {
        $query = $this->connection()->createQueryBuilder();
        $profile = $query
            ->select('display_name', 'email')
            ->from(self::TABLE)
            ->where($query->expr()->eq('principal_id', ':principalId'))
            ->setParameter('principalId', $principalId, UuidType::NAME)
            ->fetchAssociative();

        return false === $profile ? null : $profile;
    }

    /**
     * False when a concurrent request inserted the record of the same principal first.
     */
    private function insert(Uuid $principalId, ?string $displayName, ?string $email): bool
    {
        $now = $this->clock->now();
        $query = $this->connection()->createQueryBuilder()
            ->insert(self::TABLE)
            ->values([
                'principal_id' => ':principalId',
                'display_name' => ':displayName',
                'email' => ':email',
                'created_at' => ':now',
                'updated_at' => ':now',
            ])
            ->setParameter('principalId', $principalId, UuidType::NAME)
            ->setParameter('displayName', $displayName)
            ->setParameter('email', $email)
            ->setParameter('now', $now, Types::DATETIMETZ_IMMUTABLE);

        try {
            // A savepoint keeps the surrounding transaction usable after the unique violation.
            $this->connection()->transactional(static fn(): int|string => $query->executeStatement());
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    private function update(Uuid $principalId, ?string $displayName, ?string $email): void
    {
        $query = $this->connection()->createQueryBuilder();
        $query
            ->update(self::TABLE)
            ->set('display_name', ':displayName')
            ->set('email', ':email')
            ->set('updated_at', ':now')
            ->where($query->expr()->eq('principal_id', ':principalId'))
            ->setParameter('principalId', $principalId, UuidType::NAME)
            ->setParameter('displayName', $displayName)
            ->setParameter('email', $email)
            ->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE)
            ->executeStatement();
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
