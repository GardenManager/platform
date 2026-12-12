<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * Waits until Traefik routes to web and the provider: `compose up --wait` returns before Traefik has seen new
 * containers.
 */
final class Readiness
{
    public static function waitUntilRouted(int $seconds = 60): void
    {
        $urls = [Environment::app('/health/live'), Environment::provider(ProviderLogin::HEALTH_PATH)];
        $deadline = time() + $seconds;
        foreach ($urls as $url) {
            while (200 !== ($status = self::status($url))) {
                if (time() >= $deadline) {
                    throw new \RuntimeException(sprintf('%s answered %d for %d s', $url, $status, $seconds));
                }
                usleep(500_000);
            }
        }
    }

    private static function status(string $url): int
    {
        $curl = curl_init($url);
        if (false === $curl) {
            throw new \RuntimeException('curl_init() failed');
        }
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
        curl_exec($curl);

        return curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    }
}
