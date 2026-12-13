<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Fixture\PHPStan;

use Symfony\Component\Uid\Ulid;

final readonly class DoctrineSweepRepository implements SweepRepository
{
    public function __construct(
        private Ulid $cell,
    ) {}

    public function due(): iterable
    {
        return [$this->cell];
    }

    public function blank(): iterable
    {
        return $this->helper();
    }

    public function unscoped(): iterable
    {
        return [];
    }

    private function helper(): iterable
    {
        return [];
    }
}
