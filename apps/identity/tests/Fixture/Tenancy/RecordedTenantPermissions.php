<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Identity\Tenancy\Application\TenantPermissions;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use Symfony\Component\Uid\Ulid;

/**
 * Answers that the principal holds the permissions it was given, of those asked, and records each question.
 */
final class RecordedTenantPermissions implements TenantPermissions
{
    /** @var list<array{principal: string, tenant: string, permissions: list<non-empty-string>}> */
    public array $asked = [];

    /**
     * @param list<string> $held
     */
    public function __construct(
        private readonly array $held,
    ) {}

    public function held(Principal $principal, Ulid $tenantId, array $permissions): array
    {
        $this->asked[] = ['principal' => (string) $principal, 'tenant' => (string) $tenantId, 'permissions' => $permissions];

        return array_values(array_filter($permissions, fn(string $permission): bool => in_array($permission, $this->held, true)));
    }
}
