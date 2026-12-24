<?php

declare(strict_types=1);

namespace GardenManager\Web\AuditLog\Application\View;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The filters of the audit log; every filter given must match, and audit validates them. In the URL of the page they
 * are the parameters of the same names as in the query of GET audit-entries, the times in UTC without a zone, as a
 * datetime-local field writes them; in the query of audit the times are RFC 3339.
 */
final readonly class AuditLogFilter
{
    /** The entries the log shows besides its changes, which it shows without a kind. */
    public const string READS = 'read';
    public const string SWITCHES = 'authentication';
    public const string EVERYTHING = 'all';

    private const string CHANGES = 'change';
    private const string PAGE_TIME = 'Y-m-d\TH:i:s';

    /**
     * @param string|null            $actor      user:<principal id> or service:<name>
     * @param string|null            $resourceId a ULID or a UUID
     * @param DateTimeImmutable|null $from       the first instant
     * @param DateTimeImmutable|null $to         the instant after the last
     * @param string|null            $kind       READS, SWITCHES, EVERYTHING or null for the changes; an action decides without it
     */
    public function __construct(
        public ?string $actor = null,
        public ?string $action = null,
        public ?string $resourceType = null,
        public ?string $resourceId = null,
        public ?DateTimeImmutable $from = null,
        public ?DateTimeImmutable $to = null,
        public ?string $kind = null,
    ) {}

    /**
     * The filter of the parameters of a URL of the page that name a filter and have a value; a time that is none
     * filters nothing.
     *
     * @param array<array-key, mixed> $parameters
     */
    public static function fromParameters(array $parameters): self
    {
        $text = static fn(string $name): ?string => is_string($parameters[$name] ?? null) && '' !== $parameters[$name] ? $parameters[$name] : null;
        $time = static function (string $name) use ($text): ?DateTimeImmutable {
            $value = $text($name);
            $time = null === $value ? false : DateTimeImmutable::createFromFormat('!' . self::PAGE_TIME, $value, new DateTimeZone('UTC'));

            return false === $time ? null : $time;
        };

        return new self($text('actor'), $text('action'), $text('resourceType'), $text('resourceId'), $time('from'), $time('to'), $text('kind'));
    }

    /**
     * The parameters of a URL of the page for the filters that have a value.
     *
     * @return array<string, string>
     */
    public function parameters(): array
    {
        return self::given(['kind' => $this->kind, ...$this->withTimes(self::PAGE_TIME)]);
    }

    /**
     * The query parameters of GET audit-entries for the filters that have a value.
     *
     * @return array<string, string>
     */
    public function query(): array
    {
        $kind = match (true) {
            null !== $this->action, self::EVERYTHING === $this->kind => null,
            default => $this->kind ?? self::CHANGES,
        };

        return self::given(['kind' => $kind, ...$this->withTimes('Y-m-d\TH:i:s\Z')]);
    }

    public function withActor(string $actor): self
    {
        return new self($actor, $this->action, $this->resourceType, $this->resourceId, $this->from, $this->to, $this->kind);
    }

    public function withResource(string $resourceType, ?string $resourceId): self
    {
        return new self($this->actor, $this->action, $resourceType, $resourceId, $this->from, $this->to, $this->kind);
    }

    /**
     * @return array<string, string|null>
     */
    private function withTimes(string $format): array
    {
        $utc = new DateTimeZone('UTC');

        return [
            'actor' => $this->actor,
            'action' => $this->action,
            'resourceType' => $this->resourceType,
            'resourceId' => $this->resourceId,
            'from' => $this->from?->setTimezone($utc)->format($format),
            'to' => $this->to?->setTimezone($utc)->format($format),
        ];
    }

    /**
     * @param array<string, string|null> $values
     *
     * @return array<string, string>
     */
    private static function given(array $values): array
    {
        return array_filter($values, static fn(?string $value): bool => null !== $value && '' !== $value);
    }
}
