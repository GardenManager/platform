<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Exception;

use LogicException;
use RuntimeException;
use Throwable;

/**
 * The core exception type of domain and application failures that the client can act on.
 * It becomes an RFC 9457 problem: type(), title() and status() are fixed per class, the message is the
 * detail and reaches the client, and the context goes to the logs only.
 *
 * This namespace is the one shared code the Domain layer may use, so it depends on PHP alone.
 */
abstract class ProblemException extends RuntimeException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        string $detail,
        private readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        $status = $this->status();
        if ($status < 400 || $status > 499) {
            throw new LogicException(sprintf('%s has the status %d; a problem is a client error, 400 to 499.', static::class, $status));
        }
        if (1 !== preg_match('/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/', $this->type())) {
            throw new LogicException(sprintf('%s has the type "%s"; a type is a lowercase slug such as "tenant-access-revoked".', static::class, $this->type()));
        }
        parent::__construct($detail, 0, $previous);
    }

    /**
     * The stable identifier of the problem type, such as "tenant-access-revoked".
     */
    abstract public function type(): string;

    /**
     * A short English summary of the problem type, the same for every occurrence.
     */
    abstract public function title(): string;

    /**
     * The HTTP status, 400 to 499.
     */
    abstract public function status(): int;

    /**
     * The members of the problem besides its type, title, status and detail, such as the id of the resource it names,
     * for a client that acts on them. extensionSchema() describes each.
     *
     * @return array<string, int|string>
     */
    public function extensions(): array
    {
        return [];
    }

    /**
     * The JSON Schema of each member of extensions(), the same for every occurrence.
     *
     * @return array<string, array<string, mixed>>
     */
    public function extensionSchema(): array
    {
        return [];
    }

    /**
     * The seconds until the next attempt may succeed, which the answer names in Retry-After. A problem with the status
     * 429 always gives them.
     */
    public function retryAfter(): ?int
    {
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context;
    }
}
