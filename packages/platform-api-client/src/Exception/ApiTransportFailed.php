<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Exception;

use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * A call that brought no answer of a service API: the request failed or timed out, or the response was an error
 * without a problem document, such as a 502 of a proxy, or a success whose body was not a JSON object.
 */
final class ApiTransportFailed extends ApiException
{
    /**
     * @param int|null $status   the status of the response, null when there was none
     * @param bool     $timedOut whether the API did not answer within the timeout or the maximum duration of the call
     */
    private function __construct(
        string $message,
        string $method,
        string $url,
        public readonly ?int $status,
        public readonly bool $timedOut = false,
        ?TransportExceptionInterface $previous = null,
    ) {
        parent::__construct($message, $method, $url, $previous);
    }

    public static function transport(string $method, string $url, TransportExceptionInterface $exception): self
    {
        // Symfony's HttpClient throws a TimeoutException for an idle timeout only; a maximum duration and the timeouts
        // of cURL are plain transport exceptions that name the timeout before the ` for "<url>"` that ends them.
        $error = explode(' for "', $exception->getMessage(), 2)[0];
        $timedOut = $exception instanceof TimeoutExceptionInterface
            || 1 === preg_match('/\btime(d)? ?out\b|\bmax duration\b/i', $error);

        return new self(sprintf('%s %s failed: %s', $method, $url, $exception->getMessage()), $method, $url, null, $timedOut, $exception);
    }

    public static function unexpectedResponse(string $method, string $url, int $status, string $reason): self
    {
        return new self(sprintf('%s %s answered %d %s.', $method, $url, $status, $reason), $method, $url, $status);
    }
}
