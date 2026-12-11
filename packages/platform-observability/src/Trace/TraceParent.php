<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Trace;

use InvalidArgumentException;

/**
 * The value of a W3C traceparent header (Trace Context Level 1, version 00): the trace id, the id of the parent span
 * and the trace flags.
 */
final readonly class TraceParent
{
    public const string HEADER = 'traceparent';
    public const int SAMPLED = 0x01;

    private const string VERSION = '00';
    private const string INVALID_TRACE_ID = '00000000000000000000000000000000';
    private const string INVALID_PARENT_ID = '0000000000000000';

    /**
     * @param string $traceId  32 lowercase hexadecimal digits, not all zero
     * @param string $parentId 16 lowercase hexadecimal digits, not all zero
     * @param int    $flags    0 to 255
     */
    public function __construct(
        public string $traceId,
        public string $parentId,
        public int $flags,
    ) {
        if (1 !== preg_match('/^[0-9a-f]{32}$/', $traceId) || self::INVALID_TRACE_ID === $traceId) {
            throw new InvalidArgumentException(sprintf('"%s" is not a trace id.', $traceId));
        }
        if (1 !== preg_match('/^[0-9a-f]{16}$/', $parentId) || self::INVALID_PARENT_ID === $parentId) {
            throw new InvalidArgumentException(sprintf('"%s" is not a parent id.', $parentId));
        }
        if ($flags < 0 || $flags > 0xFF) {
            throw new InvalidArgumentException(sprintf('%d is not a set of trace flags.', $flags));
        }
    }

    /**
     * The trace context of a header value, or null when the value is not a valid one. A version above 00 is read
     * as 00, as the specification asks; version ff is invalid.
     */
    public static function fromHeader(string $value): ?self
    {
        $value = trim($value, " \t");
        if (1 !== preg_match('/^([0-9a-f]{2})-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})(-.*)?$/', $value, $match)) {
            return null;
        }
        [, $version, $traceId, $parentId, $flags] = $match;
        $rest = $match[5] ?? '';
        if ('ff' === $version || (self::VERSION === $version && '' !== $rest)
            || self::INVALID_TRACE_ID === $traceId || self::INVALID_PARENT_ID === $parentId) {
            return null;
        }

        return new self($traceId, $parentId, (int) hexdec($flags));
    }

    /**
     * A new trace, sampled, with random ids.
     */
    public static function newTrace(): self
    {
        do {
            $traceId = bin2hex(random_bytes(16));
        } while (self::INVALID_TRACE_ID === $traceId);

        return new self($traceId, self::newParentId(), self::SAMPLED);
    }

    /**
     * The same trace with a new parent id: the context a call made from this one carries. Only the sampled flag is
     * passed on, the one flag of version 00.
     */
    public function child(): self
    {
        return new self($this->traceId, self::newParentId(), $this->flags & self::SAMPLED);
    }

    public function isSampled(): bool
    {
        return self::SAMPLED === ($this->flags & self::SAMPLED);
    }

    public function toHeader(): string
    {
        return sprintf('%s-%s-%s-%02x', self::VERSION, $this->traceId, $this->parentId, $this->flags);
    }

    private static function newParentId(): string
    {
        do {
            $parentId = bin2hex(random_bytes(8));
        } while (self::INVALID_PARENT_ID === $parentId);

        return $parentId;
    }
}
