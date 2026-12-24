<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit;

use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;

/**
 * The address a request counts by: that of the client, as the trusted proxies of the application name it, or the /64
 * network of an IPv6 client, which has every address of it.
 */
final class ClientAddress
{
    private const string UNKNOWN = 'unknown';

    public static function of(Request $request): string
    {
        $address = $request->getClientIp();

        return null === $address || '' === $address ? self::UNKNOWN : IpUtils::anonymize($address, 0, 8);
    }
}
