<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Session;

use Redis;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Uid\Ulid;

/**
 * The tenant whose pages a user opened last, in Valkey under web:last_tenant:<principal id> for LIFETIME seconds, so
 * that it outlives the session. Only the redirect after a login reads it. The session keeps a copy, so that a page
 * writes Valkey only when the tenant changes.
 */
final readonly class LastUsedTenant
{
    public const string PREFIX = 'web:last_tenant:';
    public const int LIFETIME = 30 * 24 * 3600;
    private const string SESSION_COPY = 'tenancy.last_tenant';

    public function __construct(
        private Redis $redis,
        private RequestStack $requests,
    ) {}

    public function of(string $principalId): ?Ulid
    {
        $value = $this->redis->get(self::PREFIX . $principalId);

        return is_string($value) && Ulid::isValid($value, \Symfony\Component\Uid\Ulid::FORMAT_BASE_32) ? Ulid::fromString($value) : null;
    }

    public function remember(string $principalId, Ulid $tenantId): void
    {
        $session = $this->session();
        $copy = $principalId . ' ' . $tenantId;
        if ($copy === $session?->get(self::SESSION_COPY)) {
            return;
        }
        $this->redis->setex(self::PREFIX . $principalId, self::LIFETIME, (string) $tenantId);
        $session?->set(self::SESSION_COPY, $copy);
    }

    /**
     * Forgets $tenantId when it is the tenant the user opened last.
     */
    public function forget(string $principalId, Ulid $tenantId): void
    {
        $this->session()?->remove(self::SESSION_COPY);
        if (true === $this->of($principalId)?->equals($tenantId)) {
            $this->redis->del(self::PREFIX . $principalId);
        }
    }

    private function session(): ?SessionInterface
    {
        $request = $this->requests->getCurrentRequest();

        return null !== $request && $request->hasSession() ? $request->getSession() : null;
    }
}
