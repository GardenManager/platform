<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Exception;

use RuntimeException;
use Throwable;

/**
 * A call to a service API that did not succeed. The message names the method and the URL without its query, which may
 * hold what a user searched for, and never a token.
 */
abstract class ApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $method,
        public readonly string $url,
        ?Throwable $previous = null,
    ) {
        parent::__construct(self::withoutQueries(str_replace($url, self::withoutQuery($url), $message)), 0, $previous);
    }

    /**
     * The text with the query and the fragment cut from each absolute URL in it.
     */
    protected static function withoutQueries(string $text): string
    {
        return (string) preg_replace('~(https?://[^\s"?#]*)[?#][^\s"]*~i', '$1', $text);
    }

    private static function withoutQuery(string $url): string
    {
        return (string) preg_replace('/[?#].*$/s', '', $url);
    }
}
