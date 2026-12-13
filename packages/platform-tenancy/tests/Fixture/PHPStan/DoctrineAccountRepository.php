<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture\PHPStan;

use Symfony\Component\Uid\Uuid;

final readonly class DoctrineAccountRepository implements AccountRepository
{
    public function get(Uuid $principalId): object
    {
        return $principalId;
    }

    public function count(): int
    {
        return 0;
    }
}
