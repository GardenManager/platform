<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Infrastructure\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\User\Domain\Entity\User;
use GardenManager\Identity\User\Domain\Enum\Provisioning;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Identity\User\Domain\Persistence\UserRepository;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineUserRepository implements UserRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function provision(Uuid $principalId, ?string $displayName, ?string $email): Provisioning
    {
        $connection = $this->entityManager->getConnection();
        $parameters = ['principalId' => $principalId->toRfc4122(), 'displayName' => $displayName, 'email' => $email];

        // A concurrent insert of the same principal makes this one wait for it, then do nothing.
        $created = $connection->executeStatement(<<<'SQL'
                INSERT INTO app_user (principal_id, display_name, email, created_at, updated_at)
                VALUES (:principalId, :displayName, :email, now(), now())
                ON CONFLICT (principal_id) DO NOTHING
            SQL, $parameters);
        if (1 === $created) {
            return Provisioning::Created;
        }

        $refreshed = $connection->executeStatement(<<<'SQL'
                UPDATE app_user
                SET display_name = :displayName, email = :email, updated_at = now()
                WHERE principal_id = :principalId
                    AND (display_name, email) IS DISTINCT FROM (CAST(:displayName AS VARCHAR), CAST(:email AS VARCHAR))
            SQL, $parameters);

        return 1 === $refreshed ? Provisioning::Refreshed : Provisioning::Unchanged;
    }

    public function get(Uuid $principalId): User
    {
        return $this->entityManager->find(User::class, $principalId) ?? throw UserNotFound::withPrincipalId($principalId);
    }
}
