<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Checker;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use InvalidArgumentException;
use Redis;
use RedisException;
use Symfony\Component\Uid\Ulid;

/**
 * Keeps the activity of each principal in Valkey, as the hash `authz:principal:<principal>` with the fields `tenant`
 * and `written_until`, for a day after its last change. ValkeyConnection reports a connection it cannot open as
 * an InvalidArgumentException, and a command that fails on an open one as a RedisException.
 */
final readonly class ValkeyPrincipalActivity implements PrincipalActivity
{
    public const string KEY_PREFIX = 'authz:principal:';
    public const int TTL = 86400;

    public function __construct(
        private Redis $redis,
    ) {}

    public function read(Principal $principal): PrincipalActivityState
    {
        try {
            $values = $this->redis->hMget(self::key($principal), ['tenant', 'written_until']);
        } catch (RedisException|InvalidArgumentException $exception) {
            throw PrincipalActivityUnavailable::because($exception);
        }
        if (!is_array($values)) {
            throw PrincipalActivityUnavailable::because(new RedisException('HMGET answered no list.'));
        }
        $tenant = $values['tenant'] ?? null;
        $writtenUntil = $values['written_until'] ?? null;

        return new PrincipalActivityState(
            is_string($tenant) && '' !== $tenant ? $tenant : null,
            is_numeric($writtenUntil) ? (float) $writtenUntil : null,
        );
    }

    public function enterTenant(Principal $principal, Ulid $tenant): void
    {
        $this->write($principal, 'tenant', $tenant->toBase32());
    }

    public function recordWrite(Principal $principal, float $until): void
    {
        $this->write($principal, 'written_until', sprintf('%.6F', $until));
    }

    public static function key(Principal $principal): string
    {
        return self::KEY_PREFIX . $principal;
    }

    private function write(Principal $principal, string $field, string $value): void
    {
        $key = self::key($principal);
        try {
            $this->redis->hSet($key, $field, $value);
            $this->redis->expire($key, self::TTL);
        } catch (RedisException|InvalidArgumentException $exception) {
            throw PrincipalActivityUnavailable::because($exception);
        }
    }
}
