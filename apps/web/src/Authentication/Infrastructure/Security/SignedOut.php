<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A logout of the browser in the last LIFETIME seconds, in a cookie of its own, since the logout ends the session. Its
 * state names the logout in the URL of the signed-out page, so that no other page can lead there. The next login
 * forgets it.
 */
final readonly class SignedOut
{
    public const string COOKIE = '__Host-gm_signed_out';
    public const int LIFETIME = 600;

    private const string VALUE = '/^([0-9a-f]{32})\.(provider|local)$/D';

    /**
     * @param string $state      32 random hexadecimal digits
     * @param bool   $atProvider whether web sent the browser to the provider to end the session there too
     */
    private function __construct(
        public string $state,
        public bool $atProvider,
    ) {}

    public static function now(bool $atProvider): self
    {
        return new self(bin2hex(random_bytes(16)), $atProvider);
    }

    public static function of(Request $request): ?self
    {
        $value = $request->cookies->get(self::COOKIE);

        return is_string($value) && 1 === preg_match(self::VALUE, $value, $match) ? new self($match[1], 'provider' === $match[2]) : null;
    }

    public function isNamedBy(mixed $state): bool
    {
        return is_string($state) && hash_equals($this->state, $state);
    }

    public function rememberIn(Response $response): void
    {
        // Lax: the provider leads back from another site.
        $response->headers->setCookie(Cookie::create(self::COOKIE, $this->state . ($this->atProvider ? '.provider' : '.local'), time() + self::LIFETIME, '/', null, true, true, false, Cookie::SAMESITE_LAX));
    }

    public static function forgetIn(Response $response): void
    {
        $response->headers->clearCookie(self::COOKIE, '/', null, true, true, Cookie::SAMESITE_LAX);
    }
}
