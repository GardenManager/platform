<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Fixture;

use GardenManager\Platform\Authz\Checker\PrincipalActivity;
use GardenManager\Platform\Authz\Checker\PrincipalActivityState;
use GardenManager\Platform\Authz\Checker\PrincipalActivityUnavailable;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use RuntimeException;
use Symfony\Component\Uid\Ulid;

/**
 * The activity of the principals in memory, which counts its reads and fails every call while $unavailable is set.
 */
final class InMemoryPrincipalActivity implements PrincipalActivity
{
    /** @var array<string, PrincipalActivityState> */
    private array $states = [];

    public int $reads = 0;

    public bool $unavailable = false;

    public function read(Principal $principal): PrincipalActivityState
    {
        $this->fail();
        ++$this->reads;

        return $this->states[(string) $principal] ?? new PrincipalActivityState();
    }

    public function enterTenant(Principal $principal, Ulid $tenant): void
    {
        $this->fail();
        $this->states[(string) $principal] = new PrincipalActivityState($tenant->toBase32(), $this->states[(string) $principal]->writtenUntil ?? null);
    }

    public function recordWrite(Principal $principal, float $until): void
    {
        $this->fail();
        $this->states[(string) $principal] = new PrincipalActivityState($this->states[(string) $principal]->tenant ?? null, $until);
    }

    private function fail(): void
    {
        if ($this->unavailable) {
            throw PrincipalActivityUnavailable::because(new RuntimeException('Valkey is stopped.'));
        }
    }
}
