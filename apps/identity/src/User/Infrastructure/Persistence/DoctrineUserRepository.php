<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\User\Domain\Entity\User;
use GardenManager\Identity\User\Domain\Enum\Provisioning;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Identity\User\Domain\Persistence\UserRepository;
use GardenManager\Platform\Audit\Doctrine\EntityAudit;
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
        private EntityAudit $audit,
    ) {}

    public function provision(Uuid $principalId, ?string $displayName, ?string $email): Provisioning
    {
        $user = $this->entityManager->find(User::class, $principalId);
        if (null === $user) {
            $now = $this->clock->now();
            $created = new User($principalId, $displayName, $email, $now, $now);
            if ($this->insert($created)) {
                $this->audit->created($created);

                return Provisioning::Created;
            }

            $user = $this->entityManager->find(User::class, $principalId) ?? throw new LogicException(\sprintf('The record of principal %s vanished after a concurrent insert.', $principalId->toRfc4122()));
        }

        if ($user->hasProfile($displayName, $email)) {
            return Provisioning::Unchanged;
        }
        // A concurrent call may have stored the same profile meanwhile, which is one change.
        $this->entityManager->refresh($user, LockMode::PESSIMISTIC_WRITE);
        if ($user->hasProfile($displayName, $email)) {
            return Provisioning::Unchanged;
        }
        $user->changeProfile($displayName, $email, $this->clock->now());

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
     * False when a concurrent request inserted the record of the same principal first.
     */
    private function insert(User $user): bool
    {
        $query = $this->connection()->createQueryBuilder()
            ->insert(self::TABLE)
            ->values([
                'principal_id' => ':principalId',
                'display_name' => ':displayName',
                'email' => ':email',
                'created_at' => ':createdAt',
                'updated_at' => ':updatedAt',
            ])
            ->setParameter('principalId', $user->principalId(), UuidType::NAME)
            ->setParameter('displayName', $user->displayName())
            ->setParameter('email', $user->email())
            ->setParameter('createdAt', $user->createdAt(), Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('updatedAt', $user->updatedAt(), Types::DATETIMETZ_IMMUTABLE);

        try {
            // A savepoint keeps the surrounding transaction usable after the unique violation.
            $this->connection()->transactional(static fn(): int|string => $query->executeStatement());
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
