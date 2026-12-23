<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\User;

use DateTimeImmutable;
use GardenManager\Identity\User\Domain\Entity\User;
use GardenManager\Identity\User\Domain\Enum\Provisioning;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Identity\User\Domain\Persistence\UserRepository;
use Symfony\Component\Uid\Uuid;

final class InMemoryUserRepository implements UserRepository
{
    /** @var array<string, User> */
    private array $users = [];

    public function provision(Uuid $principalId, ?string $displayName, ?string $email): Provisioning
    {
        $key = $principalId->toRfc4122();
        $existing = $this->users[$key] ?? null;
        if (null !== $existing && $existing->displayName() === $displayName && $existing->email() === $email) {
            return Provisioning::Unchanged;
        }
        $now = new DateTimeImmutable();
        $this->users[$key] = new User($principalId, $displayName, $email, $existing?->createdAt() ?? $now, $now);

        return null === $existing ? Provisioning::Created : Provisioning::Refreshed;
    }

    public function get(Uuid $principalId): User
    {
        return $this->users[$principalId->toRfc4122()] ?? throw UserNotFound::withPrincipalId($principalId);
    }

    public function ofIds(array $principalIds): array
    {
        $ids = array_unique(array_map(static fn(Uuid $id): string => $id->toRfc4122(), $principalIds));
        sort($ids);

        return array_values(array_filter(array_map(fn(string $id): ?User => $this->users[$id] ?? null, $ids)));
    }
}
