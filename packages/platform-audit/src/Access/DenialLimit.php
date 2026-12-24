<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Access;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Redis;
use RuntimeException;
use Symfony\Component\Uid\Ulid;

/**
 * Counts the denials of a principal per minute in Valkey, in a tenant under
 * `audit:denials:<principal>:<tenant>:<minute>`, outside every tenant under `audit:denials:<principal>:cell:<minute>` and
 * all of them under `audit:denials:<principal>:<minute>`, keys that expire a minute after their own.
 */
final readonly class DenialLimit
{
    /**
     * The denials of a principal in a tenant, or outside every tenant, that the audit log records in a minute.
     */
    public const int TENANT_LIMIT = 10;

    /**
     * The denials of a principal, inside and outside the tenants, that the audit log records in a minute.
     */
    public const int PRINCIPAL_LIMIT = 30;

    public const int WINDOW = 60;
    public const string KEY_PREFIX = 'audit:denials:';

    /**
     * In place of the tenant in the key of the denials outside every tenant.
     */
    private const string CELL = 'cell';

    public function __construct(
        private Redis $redis,
        private ClockInterface $clock,
    ) {}

    /**
     * Counts one more denial of the principal in the tenant, or outside every tenant for null, and answers its denials in
     * this minute, this one included.
     *
     * @throws RuntimeException|InvalidArgumentException when Valkey cannot count, the latter from ValkeyConnection
     */
    public function count(Principal $principal, ?Ulid $tenantId): DenialCount
    {
        $minute = intdiv($this->clock->now()->getTimestamp(), self::WINDOW);

        return new DenialCount(
            $this->increment(sprintf('%s%s:%s:%d', self::KEY_PREFIX, $principal, $tenantId?->toBase32() ?? self::CELL, $minute)),
            $this->increment(sprintf('%s%s:%d', self::KEY_PREFIX, $principal, $minute)),
        );
    }

    private function increment(string $key): int
    {
        $count = $this->redis->incr($key);
        if (!is_int($count)) {
            throw new RuntimeException('Valkey did not count the denial.');
        }
        if (1 === $count) {
            $this->redis->expire($key, 2 * self::WINDOW);
        }

        return $count;
    }
}
