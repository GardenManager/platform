<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Exception;

use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Throwable;

/**
 * OpenFGA did not answer, or answered with an error that a later attempt may not repeat: the request failed or timed
 * out, the status was 5xx, 429, a throttled 422 or an aborted 409, or a success had a body the client cannot read; or
 * the settings of the client are missing or invalid.
 */
final class OpenFgaUnavailable extends OpenFgaException
{
    /**
     * @param int|null $status   the status of the response, null when there was none
     * @param bool     $timedOut whether OpenFGA did not answer within the timeout of the call
     */
    private function __construct(
        string $message,
        string $operation,
        public readonly ?int $status,
        public readonly bool $timedOut = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $operation, $previous);
    }

    public static function transport(string $operation, TransportExceptionInterface $exception): self
    {
        // An idle timeout is a TimeoutException; the maximum duration and the timeouts of cURL are plain transport
        // exceptions that name the timeout before the ` for "<url>"` that ends them.
        $error = explode(' for "', $exception->getMessage(), 2)[0];
        $timedOut = $exception instanceof TimeoutExceptionInterface
            || 1 === preg_match('/\btime(d)? ?out\b|\bmax duration\b/i', $error);

        return new self(sprintf('The OpenFGA %s failed: %s', $operation, $exception->getMessage()), $operation, null, $timedOut, $exception);
    }

    public static function error(string $operation, int $status, string $code, string $message): self
    {
        return new self(sprintf('The OpenFGA %s answered %d %s: %s', $operation, $status, $code, $message), $operation, $status);
    }

    public static function notConfigured(string $operation, Throwable $reason): self
    {
        return new self(sprintf('The OpenFGA %s has no settings: %s', $operation, $reason->getMessage()), $operation, null, false, $reason);
    }

    public static function unexpectedResponse(string $operation, int $status, string $reason): self
    {
        return new self(sprintf('The OpenFGA %s answered %d %s.', $operation, $status, $reason), $operation, $status);
    }
}
