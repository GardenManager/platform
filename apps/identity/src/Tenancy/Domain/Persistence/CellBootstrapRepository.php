<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Persistence;

use GardenManager\Identity\Tenancy\Domain\Entity\BootstrapAudit;
use GardenManager\Identity\Tenancy\Domain\Entity\CellBootstrap;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Component\Uid\Uuid;

#[TenantLess(reason: 'The namespace and first operator belong to the whole installation.')]
interface CellBootstrapRepository
{
    public function lock(): ?CellBootstrap;

    public function isEmptyCell(): bool;

    public function isOperator(Uuid $principalId): bool;

    public function save(CellBootstrap $cell, BootstrapAudit $record): void;
}
