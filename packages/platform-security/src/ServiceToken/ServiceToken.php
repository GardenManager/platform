<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\ServiceToken;

use SensitiveParameter;

/**
 * An access token of a service, with the times until which a call may use it.
 */
final readonly class ServiceToken
{
    /** Seconds before its expiry from which a token is replaced, half of its lifetime at most. */
    private const int LEEWAY = 30;
    /** Seconds a token must still be valid for a call to use it when no new one comes. */
    private const int LAST_USE = 5;

    /**
     * @param non-empty-string $value
     * @param int              $refreshAt the Unix time from which a new token is due
     * @param int              $expiresAt the Unix time
     */
    public function __construct(
        #[SensitiveParameter]
        public string $value,
        public int $refreshAt,
        public int $expiresAt,
    ) {}

    /**
     * @param non-empty-string $value
     * @param int              $issuedAt the Unix time at which the token was asked for
     * @param int              $lifetime in seconds
     */
    public static function issued(#[SensitiveParameter] string $value, int $issuedAt, int $lifetime): self
    {
        return new self($value, $issuedAt + $lifetime - min(self::LEEWAY, intdiv($lifetime + 1, 2)), $issuedAt + $lifetime);
    }

    public function isFresh(int $now): bool
    {
        return $now < $this->refreshAt;
    }

    public function isUsable(int $now): bool
    {
        return $now < $this->expiresAt - self::LAST_USE;
    }

    /**
     * @return array<string, int|string>
     */
    public function __debugInfo(): array
    {
        return ['value' => '[redacted]', 'refreshAt' => $this->refreshAt, 'expiresAt' => $this->expiresAt];
    }
}
