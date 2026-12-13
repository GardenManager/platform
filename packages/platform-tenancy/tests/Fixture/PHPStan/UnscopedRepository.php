<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture\PHPStan;

use Symfony\Component\Uid\Ulid;

interface UnscopedRepository
{
    public function find(Ulid $id): ?Plant;

    public function all(): iterable;

    public function named(string $tenantId, string $name): ?Plant;

    public function maybe(?Ulid $tenantId, Ulid $id): ?Plant;

    public function add(Note $note): void;
}
