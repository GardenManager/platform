<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * Reads traces from the Jaeger query API at TRACES_URL, with the bearer token TRACES_TOKEN when it is set.
 */
final class Traces
{
    /** How much of an unexpected answer a failure quotes. */
    private const int QUOTED = 500;

    /**
     * The trace $id as the backend holds it now, or null while the backend answers that it holds none of its spans.
     *
     * @throws TracesUnavailable when the trace API does not answer or answers with a server error
     */
    public static function find(string $id): ?Trace
    {
        $url = Environment::traces('/api/traces/' . $id);
        $curl = curl_init($url);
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
        if (!is_string($body) || $status >= 500 || 0 === $status) {
            throw new TracesUnavailable(sprintf('GET %s answered %d: %s', $url, $status, is_string($body) ? substr($body, 0, self::QUOTED) : curl_error($curl)));
        }
        if (404 === $status && self::notFound($body)) {
            return null;
        }
        if (200 !== $status) {
            throw new \RuntimeException(sprintf('GET %s answered %d, which is no answer of a Jaeger query API: %s', $url, $status, substr($body, 0, self::QUOTED)));
        }

        return Trace::fromJaeger($id, $body);
    }

    /**
     * Whether $body is the answer of a Jaeger query API for a trace it does not hold.
     */
    private static function notFound(string $body): bool
    {
        $answer = json_decode($body, true);
        $errors = is_array($answer) && is_array($answer['errors'] ?? null) ? $answer['errors'] : [];

        return [] !== array_filter($errors, static fn(mixed $error): bool => is_array($error) && 404 === ($error['code'] ?? null));
    }
}
