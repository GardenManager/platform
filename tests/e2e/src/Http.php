<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * Requests of the runner itself, past the browser.
 */
final class Http
{
    /**
     * The JSON object of a successful answer, empty for one without a body.
     *
     * @param non-empty-string $method
     * @param list<string>     $headers
     *
     * @return array<array-key, mixed>
     */
    public static function json(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        [$status, $answer] = self::send($method, $url, ['Accept: application/json', ...$headers], $body);
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException(sprintf('%s %s answered %d: %s', $method, $url, $status, $answer));
        }
        $data = '' === $answer ? [] : json_decode($answer, true, flags: JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : [];
    }

    /**
     * The URL that a GET is redirected to.
     *
     * @param list<string> $headers
     */
    public static function redirect(string $url, array $headers = []): string
    {
        [$status, , $location] = self::send('GET', $url, $headers, null);

        return '' !== $location ? $location : throw new \RuntimeException(sprintf('GET %s answered %d and redirects nowhere', explode('?', $url)[0], $status));
    }

    /**
     * @param non-empty-string $method
     * @param list<string>     $headers
     *
     * @return array{int, string, string} the status, the body and where the answer redirects to
     */
    private static function send(string $method, string $url, array $headers, ?string $body): array
    {
        $curl = curl_init($url);
        if (false === $curl) {
            throw new \RuntimeException('curl_init() failed');
        }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if (null !== $body) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $answer = curl_exec($curl);
        if (!is_string($answer)) {
            throw new \RuntimeException(sprintf('%s %s failed: %s', $method, explode('?', $url)[0], curl_error($curl)));
        }
        $location = curl_getinfo($curl, CURLINFO_REDIRECT_URL);

        return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $answer, is_string($location) ? $location : ''];
    }
}
