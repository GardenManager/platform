<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy;

use GardenManager\Platform\Tenancy\Exception\TenantNotAvailable;
use LogicException;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The tenant of the current request or message.
 *
 * TenantResolver fills it for every main request: with the tenant in the URL of a tenant-scoped route, or as
 * tenant-less on any other route. A consumer of messages enters the tenant of each message. It is reset before the
 * next request of a worker and after each message of a Messenger worker.
 */
final class TenantContext implements ResetInterface
{
    private ?Ulid $tenantId = null;

    /**
     * @var array{string, string}|null the subject and the reason of a tenant-less context
     */
    private ?array $tenantLess = null;

    /**
     * @throws TenantNotAvailable on a tenant-less route or message, and where no tenant was resolved
     */
    public function tenantId(): Ulid
    {
        if (null !== $this->tenantId) {
            return $this->tenantId;
        }
        if (null !== $this->tenantLess) {
            throw TenantNotAvailable::tenantLess(...$this->tenantLess);
        }

        throw TenantNotAvailable::unresolved();
    }

    /**
     * The tenant, or null outside one: for code that also runs outside a tenant, such as logging.
     */
    public function current(): ?Ulid
    {
        return $this->tenantId;
    }

    public function enter(Ulid $tenantId): void
    {
        $this->assertUnresolved();
        $this->tenantId = $tenantId;
    }

    /**
     * @param string $subject what acts without a tenant, such as 'The route "home_landing"'
     */
    public function enterTenantLess(string $subject, string $reason): void
    {
        $this->assertUnresolved();
        $this->tenantLess = [$subject, $reason];
    }

    public function reset(): void
    {
        $this->tenantId = null;
        $this->tenantLess = null;
    }

    private function assertUnresolved(): void
    {
        if (null !== $this->tenantId || null !== $this->tenantLess) {
            throw new LogicException('The tenant context is already resolved; reset it before entering another.');
        }
    }
}
