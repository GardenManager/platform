<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Checker;

use GardenManager\Platform\Authz\Consistency;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Tenancy\TenantContext;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Chooses the consistency of a check: higher consistency, which reads the datastore of OpenFGA, for a check that
 * guards an access change, for the first check of a principal in a tenant after one in another tenant, and for the
 * checks of a principal within OWN_WRITE_WINDOW seconds after its own authorization write; otherwise the default,
 * which may answer from the caches. Where the activity of the principal cannot be read, every check asks for higher
 * consistency. It reads the activity of each principal once per request or message.
 */
final class ConsistencyPolicy implements ResetInterface
{
    /** The TTL of the check caches of OpenFGA. */
    public const float OWN_WRITE_WINDOW = 10.0;

    /** @var array<string, PrincipalActivityState|null> null where the activity could not be read */
    private array $states = [];

    public function __construct(
        private readonly PrincipalActivity $activity,
        private readonly TenantContext $tenants,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {}

    public function consistency(Principal $principal, ObjectReference $object, bool $accessChange): Consistency
    {
        if ($accessChange) {
            return Consistency::HigherConsistency;
        }
        $state = $this->state($principal);
        if (null === $state
            || (null !== $state->writtenUntil && $state->writtenUntil > $this->now())
            || (null !== ($tenant = $this->tenantOf($object)) && $tenant->toBase32() !== $state->tenant)) {
            return Consistency::HigherConsistency;
        }

        return Consistency::MinimizeLatency;
    }

    /**
     * Records the tenant of a check that OpenFGA answered as the last tenant of the principal.
     */
    public function answered(Principal $principal, ObjectReference $object): void
    {
        $tenant = $this->tenantOf($object);
        $state = $this->states[(string) $principal] ?? null;
        if (null === $tenant || null === $state || $tenant->toBase32() === $state->tenant) {
            return;
        }
        try {
            $this->activity->enterTenant($principal, $tenant);
        } catch (PrincipalActivityUnavailable $exception) {
            $this->unavailable($principal, $exception);

            return;
        }
        $this->states[(string) $principal] = new PrincipalActivityState($tenant->toBase32(), $state->writtenUntil);
    }

    /**
     * Opens the window of an authorization write of the principal.
     */
    public function written(Principal $principal): void
    {
        try {
            $this->activity->recordWrite($principal, $this->now() + self::OWN_WRITE_WINDOW);
        } catch (PrincipalActivityUnavailable $exception) {
            $this->unavailable($principal, $exception);
            $this->states[(string) $principal] = null;

            return;
        }
        unset($this->states[(string) $principal]);
    }

    public function reset(): void
    {
        $this->states = [];
    }

    private function state(Principal $principal): ?PrincipalActivityState
    {
        $key = (string) $principal;
        if (array_key_exists($key, $this->states)) {
            return $this->states[$key];
        }
        try {
            return $this->states[$key] = $this->activity->read($principal);
        } catch (PrincipalActivityUnavailable $exception) {
            $this->unavailable($principal, $exception);

            return $this->states[$key] = null;
        }
    }

    /**
     * The tenant of the request or message, else the tenant that is the object.
     */
    private function tenantOf(ObjectReference $object): ?Ulid
    {
        $tenant = $this->tenants->current();
        if (null !== $tenant) {
            return $tenant;
        }

        return 'tenant' === $object->type ? Ulid::fromString($object->id->toBase32()) : null;
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }

    private function unavailable(Principal $principal, PrincipalActivityUnavailable $exception): void
    {
        $this->logger->warning('The checks of {principal} ask for higher consistency: {reason}', [
            'principal' => (string) $principal,
            'reason' => $exception->getMessage(),
            'exception' => $exception,
        ]);
    }
}
