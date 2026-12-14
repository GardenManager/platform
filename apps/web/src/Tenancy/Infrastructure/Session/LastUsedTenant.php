<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Session;

use Redis;
use Symfony\Component\Uid\Ulid;

/**
 * The tenant whose pages a user opened last, in Valkey under web:last_tenant:<principal id> for LIFETIME seconds after
 * its last use, so that it outlives the session and follows the user to every browser (ADR-021). Only the redirect
 * after a login reads it.
 */
final readonly class LastUsedTenant
{
    public const string PREFIX = 'web:last_tenant:';
    public const int LIFETIME = 30 * 24 * 3600;

    public function __construct(
        private Redis $redis,
    ) {}

    public function of(string $principalId): ?Ulid
    {
        $value = $this->redis->get(self::PREFIX . $principalId);

        return is_string($value) && Ulid::isValid($value, \Symfony\Component\Uid\Ulid::FORMAT_BASE_32) ? Ulid::fromString($value) : null;
    }

    /**
     * Makes $tenantId the last-used tenant: it extends the life of the value, and writes it only when Valkey names
     * another tenant.
     */
    public function remember(string $principalId, Ulid $tenantId): void
    {
        $current = $this->redis->getEx(self::PREFIX . $principalId, ['EX' => self::LIFETIME]);
        if ($current !== (string) $tenantId) {
            $this->redis->setex(self::PREFIX . $principalId, self::LIFETIME, (string) $tenantId);
        }
    }

    /**
     * Forgets $tenantId when it is the tenant the user opened last.
     */
    public function forget(string $principalId, Ulid $tenantId): void
    {
        if (true === $this->of($principalId)?->equals($tenantId)) {
            $this->redis->del(self::PREFIX . $principalId);
        }
    }
}
