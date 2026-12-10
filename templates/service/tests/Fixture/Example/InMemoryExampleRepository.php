<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Fixture\Example;

use GardenManager\Skeleton\Example\Domain\Entity\Example;
use GardenManager\Skeleton\Example\Domain\Exception\ExampleNotFound;
use GardenManager\Skeleton\Example\Domain\Persistence\ExampleRepository;
use Symfony\Component\Uid\Ulid;

final class InMemoryExampleRepository implements ExampleRepository
{
    /** @var array<string, Example> */
    private array $examples = [];

    public function add(Example $example): void
    {
        $this->examples[(string) $example->id()] = $example;
    }

    public function get(Ulid $tenantId, Ulid $id): Example
    {
        $example = $this->examples[(string) $id] ?? null;
        if (null === $example || !$example->tenantId()->equals($tenantId)) {
            throw ExampleNotFound::inTenant($tenantId, $id);
        }

        return $example;
    }
}
