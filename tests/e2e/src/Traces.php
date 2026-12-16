<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * Reads traces from the Jaeger query API at TRACES_URL, with the bearer token TRACES_TOKEN when it is set.
 */
final class Traces
{
    /**
     * The trace $id as the backend holds it now, or null while it holds none of its spans.
     */
    public static function find(string $id): ?Trace
    {
        $path = '/api/traces/' . $id;
        $curl = curl_init(Environment::traces($path));
        if (false === $curl) {
            throw new \RuntimeException('curl_init() failed');
        }
        $headers = ['Accept: application/json'];
        $token = Environment::optional('TRACES_TOKEN');
        if (null !== $token) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => $headers]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (404 === $status) {
            return null;
        }
        if (!is_string($body) || 200 !== $status) {
            throw new \RuntimeException(sprintf('GET %s of the trace API answered %d: %s', $path, $status, is_string($body) ? $body : curl_error($curl)));
        }

        return Trace::fromJaeger($id, $body);
    }
}
