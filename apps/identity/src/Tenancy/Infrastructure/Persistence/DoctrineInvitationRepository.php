<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use GardenManager\Identity\Tenancy\Domain\Entity\Invitation;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationState;
use GardenManager\Identity\Tenancy\Domain\Enum\InvitationStatus;
use GardenManager\Identity\Tenancy\Domain\Persistence\InvitationRepository;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationReference;
use SortDirection;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;
use UnexpectedValueException;

final readonly class DoctrineInvitationRepository implements InvitationRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function add(Invitation $invitation): void
    {
        $this->entityManager->persist($invitation);
    }

    public function remove(Invitation $invitation): void
    {
        $this->entityManager->remove($invitation);
    }

    public function find(Ulid $tenantId, Ulid $invitationId): ?Invitation
    {
        return $this->one($this->invitation($tenantId, $invitationId)->getQuery());
    }

    public function findForUpdate(Ulid $tenantId, Ulid $invitationId): ?Invitation
    {
        return $this->one(self::forUpdate($this->invitation($tenantId, $invitationId)));
    }

    public function findByToken(Ulid $tenantId, string $tokenHash): ?Invitation
    {
        return $this->one($this->withToken($tenantId, $tokenHash)->getQuery());
    }

    public function findByTokenForUpdate(Ulid $tenantId, string $tokenHash): ?Invitation
    {
        return $this->one(self::forUpdate($this->withToken($tenantId, $tokenHash)));
    }

    public function findOpenFor(Ulid $tenantId, string $email): ?Invitation
    {
        return $this->one($this->openFor($tenantId, $email)->getQuery());
    }

    public function findOpenForUpdate(Ulid $tenantId, string $email): ?Invitation
    {
        return $this->one(self::forUpdate($this->openFor($tenantId, $email)));
    }

    public function newestOlderThan(Ulid $tenantId, ?Ulid $olderThan, int $limit, ?InvitationState $state = null): array
    {
        $query = $this->listed($tenantId, $state)->orderBy('i.id', SortDirection::Descending)->setMaxResults($limit);
        if (null !== $olderThan) {
            $query->andWhere('i.id < :olderThan')->setParameter('olderThan', $olderThan, UlidType::NAME);
        }

        /** @var list<Invitation> */
        return $query->getQuery()->getResult();
    }

    public function oldestNewerThan(Ulid $tenantId, Ulid $newerThan, int $limit, ?InvitationState $state = null): array
    {
        /** @var list<Invitation> */
        return $this->listed($tenantId, $state)
            ->andWhere('i.id > :newerThan')
            ->setParameter('newerThan', $newerThan, UlidType::NAME)
            ->orderBy('i.id', SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function findByTokenHash(string $tokenHash): ?InvitationReference
    {
        $connection = $this->entityManager->getConnection();
        $row = $connection->createQueryBuilder()
            ->select('i.tenant_id', 'i.id', 'i.status', 'i.expires_at')
            ->from('invitation_by_token_hash(:hash)', 'i')
            ->setParameter('hash', $tokenHash)
            ->fetchAssociative();
        if (false === $row) {
            return null;
        }
        $tenantId = $connection->convertToPHPValue($row['tenant_id'] ?? null, UlidType::NAME);
        $id = $connection->convertToPHPValue($row['id'] ?? null, UlidType::NAME);
        $expiresAt = $connection->convertToPHPValue($row['expires_at'] ?? null, Types::DATETIMETZ_IMMUTABLE);
        $status = is_string($row['status'] ?? null) ? InvitationStatus::from($row['status']) : null;
        if (!$tenantId instanceof Ulid || !$id instanceof Ulid || null === $status || !$expiresAt instanceof DateTimeImmutable) {
            throw new UnexpectedValueException('The lookup by a token answered no invitation.');
        }

        return new InvitationReference($tenantId, $id, $status, $expiresAt);
    }

    private function listed(Ulid $tenantId, ?InvitationState $state): QueryBuilder
    {
        $query = $this->ofTenant($tenantId);
        if (null !== $state) {
            $query->andWhere('i.status IN (:statuses)')->setParameter('statuses', array_map(static fn(InvitationStatus $status): string => $status->value, $state->statuses()), ArrayParameterType::STRING);
        }

        return $query;
    }

    private function invitation(Ulid $tenantId, Ulid $invitationId): QueryBuilder
    {
        return $this->ofTenant($tenantId)->andWhere('i.id = :invitationId')->setParameter('invitationId', $invitationId, UlidType::NAME);
    }

    private function withToken(Ulid $tenantId, string $tokenHash): QueryBuilder
    {
        return $this->ofTenant($tenantId)->andWhere('i.tokenHash = :tokenHash')->setParameter('tokenHash', $tokenHash);
    }

    private function openFor(Ulid $tenantId, string $email): QueryBuilder
    {
        return $this->ofTenant($tenantId)->andWhere('i.email = :email')->setParameter('email', $email);
    }

    /**
     * @return Query<mixed, mixed>
     */
    private static function forUpdate(QueryBuilder $query): Query
    {
        return $query->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true);
    }

    private function ofTenant(Ulid $tenantId): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Invitation::class, 'i')
            ->where('IDENTITY(i.tenant) = :tenantId')
            ->setParameter('tenantId', $tenantId, UlidType::NAME);
    }

    /**
     * @param Query<mixed, mixed> $query
     */
    private function one(Query $query): ?Invitation
    {
        $invitation = $query->getOneOrNullResult();

        return $invitation instanceof Invitation ? $invitation : null;
    }
}
