<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tenancy\Domain\Entity\Organization;
use GardenManager\Identity\Tenancy\Domain\Persistence\OrganizationRepository;
use GardenManager\Platform\Audit\Doctrine\EntityAudit;
use LogicException;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineOrganizationRepository implements OrganizationRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EntityAudit $audit,
    ) {}

    public function add(Organization $organization): void
    {
        $this->entityManager->persist($organization);
    }

    public function addPersonal(Organization $organization): bool
    {
        $principalId = $organization->personalPrincipalId() ?? throw new LogicException(sprintf('Organization %s is not a personal organization.', $organization->id()));
        $query = $this->entityManager->getConnection()->createQueryBuilder()
            ->insert('organization')
            ->values([
                'id' => ':id',
                'name' => ':name',
                'created_at' => ':createdAt',
                'personal_principal_id' => ':principalId',
            ])
            ->setParameter('id', $organization->id(), UlidType::NAME)
            ->setParameter('name', $organization->name())
            ->setParameter('createdAt', $organization->createdAt(), Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('principalId', $principalId, UuidType::NAME);

        try {
            // A savepoint keeps the surrounding transaction usable after the unique violation.
            $this->entityManager->getConnection()->transactional(static fn(): int|string => $query->executeStatement());
        } catch (UniqueConstraintViolationException) {
            return false;
        }
        $this->audit->created($organization);

        return true;
    }

    public function find(Ulid $organizationId): ?Organization
    {
        return $this->entityManager->find(Organization::class, $organizationId);
    }

    public function findForUpdate(Ulid $organizationId): ?Organization
    {
        return $this->entityManager->find(Organization::class, $organizationId, LockMode::PESSIMISTIC_WRITE);
    }

    public function removeWithoutTenants(Organization $organization): bool
    {
        $connection = $this->entityManager->getConnection();
        try {
            // A savepoint keeps the surrounding transaction usable after the violation, and the admins.
            $connection->transactional(static function () use ($connection, $organization): void {
                foreach (['organization_admin' => 'organization_id', 'organization' => 'id'] as $table => $column) {
                    $connection->createQueryBuilder()
                        ->delete($table)
                        ->where(sprintf('%s = :organization', $column))
                        ->setParameter('organization', $organization->id(), UlidType::NAME)
                        ->executeStatement();
                }
            });
        } catch (ForeignKeyConstraintViolationException) {
            return false;
        }
        $this->audit->deleted($organization);

        return true;
    }

    public function findPersonal(Uuid $principalId): ?Organization
    {
        return $this->entityManager->getRepository(Organization::class)->findOneBy(['personalPrincipalId' => $principalId]);
    }
}
