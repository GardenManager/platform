<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\CellBootstrap;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Component\Uid\Uuid;

#[TenantLess(reason: 'The namespace and first operator belong to the whole installation.')]
interface CellBootstrapRepository
{
    public function lock(): ?CellBootstrap;

    /**
     * The row locked for share until the transaction ends.
     */
    public function findForShare(): ?CellBootstrap;

    public function isEmptyCell(): bool;

    public function isOperator(Uuid $principalId): bool;

    public function save(CellBootstrap $cell): void;
}
