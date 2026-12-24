<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Http\Api;

use DateTimeZone;
use GardenManager\Audit\AuditLog\Application\View\AuditEntryView;

/**
 * An entry of an audit log as GET /v1/tenants/{tenantId}/audit-entries and GET /v1/cell/audit-entries list it: its time in RFC 3339 in UTC, its
 * resource id in the lowercase RFC 4122 form of the audit event.
 */
final readonly class AuditEntryResource
{
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function __construct(
        public string $id,
        public string $occurredAt,
        public string $actor,
        public ?string $onBehalfOf,
        public string $action,
        public string $resourceType,
        public ?string $resourceId,
        public ?array $before,
        public ?array $after,
        public string $traceId,
    ) {}

    public static function fromView(AuditEntryView $view): self
    {
        return new self(
            $view->id->toBase32(),
            $view->occurredAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            $view->actor,
            $view->onBehalfOf,
            $view->action,
            $view->resourceType,
            $view->resourceId?->toRfc4122(),
            $view->before,
            $view->after,
            $view->traceId,
        );
    }
}
