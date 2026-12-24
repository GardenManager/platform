<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Persistence;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use GardenManager\Identity\Tenancy\Domain\Entity\CellBootstrap;
use GardenManager\Identity\Tenancy\Domain\Persistence\CellBootstrapRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineCellBootstrapRepository implements CellBootstrapRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        #[Autowire(env: 'CELL_NAMESPACE')]
        private string $cellNamespace,
    ) {}

    public function lock(): ?CellBootstrap
    {
        return $this->locked(LockMode::PESSIMISTIC_WRITE);
    }

    public function findForShare(): ?CellBootstrap
    {
        return $this->locked(LockMode::PESSIMISTIC_READ);
    }

    public function isEmptyCell(): bool
    {
        return array_all(['app_user', 'organization'], fn(string $table): bool => false === $this->entityManager->getConnection()->createQueryBuilder()->select('1')->from($table)->setMaxResults(1)->fetchOne());
    }

    public function isOperator(Uuid $principalId): bool
    {
        return null !== $this->entityManager->getRepository(CellBootstrap::class)->findOneBy([
            'operatorId' => $principalId,
            'cellNamespace' => Uuid::fromString($this->cellNamespace),
        ]);
    }

    public function save(CellBootstrap $cell): void
    {
        $this->entityManager->persist($cell);
    }

    private function locked(LockMode $mode): ?CellBootstrap
    {
        /** @var CellBootstrap|null */
        return $this->entityManager->createQueryBuilder()
            ->select('cell')->from(CellBootstrap::class, 'cell')
            ->getQuery()->setLockMode($mode)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }
}
