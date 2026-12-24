<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

use Closure;

/**
 * An access token that the provider revoked while a request used it: the API at one base URI refuses it.
 */
final class RevokedAccessToken
{
    private static ?string $authorization = null;
    private static string $baseUri = '';
    private static ?Closure $onRefusal = null;

    /**
     * @param Closure(): void $onRefusal what another request does before the API refuses the token
     */
    public static function at(string $baseUri, string $accessToken, Closure $onRefusal): void
    {
        self::$baseUri = $baseUri;
        self::$authorization = 'Bearer ' . $accessToken;
        self::$onRefusal = $onRefusal;
    }

    public static function forget(): void
    {
        self::$authorization = null;
        self::$onRefusal = null;
    }

    public static function isRefused(string $url, string $authorization): bool
    {
        if (null === self::$authorization || self::$authorization !== $authorization || !str_starts_with($url, self::$baseUri)) {
            return false;
        }
        if (null !== self::$onRefusal) {
            (self::$onRefusal)();
        }

        return true;
    }
}
