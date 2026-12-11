<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Exception;

use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * A call that brought no answer of a service API: the request failed or timed out, or the response was an error
 * without a problem document, such as a 502 of a proxy, or a success whose body was not a JSON object.
 */
final class ApiTransportFailed extends ApiException
{
    /**
     * @param int|null $status the status of the response, null when there was none
     */
    private function __construct(string $message, string $method, string $url, public readonly ?int $status, ?TransportExceptionInterface $previous = null)
    {
        parent::__construct($message, $method, $url, $previous);
    }

    public static function transport(string $method, string $url, TransportExceptionInterface $exception): self
    {
        return new self(sprintf('%s %s failed: %s', $method, $url, $exception->getMessage()), $method, $url, null, $exception);
    }

    public static function unexpectedResponse(string $method, string $url, int $status, string $reason): self
    {
        return new self(sprintf('%s %s answered %d %s.', $method, $url, $status, $reason), $method, $url, $status);
    }
}
