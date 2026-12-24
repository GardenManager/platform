<?php

declare(strict_types=1);

namespace GardenManager\Web\AuditLog\Infrastructure\Table;

use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Platform\Observability\Log\PrincipalIdSource;
use GardenManager\Web\AuditLog\Application\Query\AuditLogApi;
use GardenManager\Web\AuditLog\Application\View\AuditEntry;
use GardenManager\Web\AuditLog\Application\View\AuditLogFilter;
use GardenManager\Web\AuditLog\Infrastructure\Presentation\GrafanaTraceLinks;
use GardenManager\Web\DesignSystem\Application\Query\TableSource;
use GardenManager\Web\DesignSystem\Application\View\Column;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The audit log of the tenant that the page gives as the parameter tenant, filtered by the other parameters, newest
 * first, the only order audit knows. A row holds the texts and links of its cells: the time in UTC, the actor and the
 * user a service acted for, with the signed-in user as you, the action, the resource, the changed fields and the link
 * to the trace; an actor and a resource link to the log filtered by them.
 */
#[AsTaggedItem('audit_log.entries')]
final readonly class AuditEntriesTable implements TableSource
{
    public function __construct(
        private AuditLogApi $api,
        private UrlGeneratorInterface $urls,
        private PrincipalIdSource $principal,
        private GrafanaTraceLinks $traces,
    ) {}

    public function caption(): TranslatableInterface
    {
        return new TranslatableMessage('list.caption', domain: 'audit_log');
    }

    public function columns(): array
    {
        return [
            new Column('occurredAt', new TranslatableMessage('entry.occurred_at.label', domain: 'audit_log')),
            new Column('actor', new TranslatableMessage('entry.actor.label', domain: 'audit_log')),
            new Column('action', new TranslatableMessage('entry.action.label', domain: 'audit_log')),
            new Column('resource', new TranslatableMessage('entry.resource.label', domain: 'audit_log')),
            new Column('changes', new TranslatableMessage('entry.changes.label', domain: 'audit_log')),
        ];
    }

    public function defaultSort(): Sort
    {
        return new Sort('occurredAt', descending: true);
    }

    public function page(Sort $sort, ?string $cursor, array $parameters): CursorPage
    {
        $tenant = $parameters['tenant'] ?? '';
        if (!Ulid::isValid($tenant, \Symfony\Component\Uid\Ulid::FORMAT_BASE_32)) {
            throw new LogicException('The audit log table needs the ULID of its tenant as the parameter tenant.');
        }
        $filter = AuditLogFilter::fromParameters($parameters);
        $entries = $this->api->entries(Ulid::fromString($tenant), $filter, $cursor);
        $you = $this->principal->principalId();
        $you = null === $you ? null : 'user:' . $you;

        return new CursorPage(
            array_map(fn(AuditEntry $entry): array => $this->row($entry, $tenant, $filter, $you), $entries->items),
            $entries->next,
            $entries->previous,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function row(AuditEntry $entry, string $tenant, AuditLogFilter $filter, ?string $you): array
    {
        // A user shows by the principal id, as the actor does.
        $resourceId = 'identity.user' === $entry->resourceType ? $entry->resourceId?->toRfc4122() : $entry->resourceId?->toBase32();
        $fields = self::changes($entry->before, $entry->after);

        return [
            'id' => (string) $entry->id,
            'occurredAt' => $entry->occurredAt->format('Y-m-d H:i:s'),
            'occurredAtIso' => $entry->occurredAt->format('Y-m-d\TH:i:s\Z'),
            'actor' => $entry->actor,
            'actorIsYou' => $entry->actor === $you,
            'actorUrl' => $this->log($tenant, $filter->withActor($entry->actor)),
            'onBehalfOf' => $entry->onBehalfOf,
            'onBehalfOfIsYou' => null !== $entry->onBehalfOf && $entry->onBehalfOf === $you,
            'action' => $entry->action,
            'actionLabel' => self::action($entry->action),
            'resource' => $entry->resourceType,
            'resourceType' => $entry->resourceType,
            'resourceLabel' => self::resource($entry->resourceType),
            'resourceId' => $resourceId,
            'resourceUrl' => $this->log($tenant, $filter->withResource($entry->resourceType, $resourceId)),
            'isRead' => $entry->isRead(),
            'readCount' => is_int($entry->after['count'] ?? null) ? $entry->after['count'] : 0,
            'changes' => (string) count($fields),
            'fields' => $fields,
            'traceId' => $entry->traceId,
            'traceUrl' => $this->traces->of($entry->traceId, $entry->occurredAt),
        ];
    }

    private function log(string $tenant, AuditLogFilter $filter): string
    {
        return $this->urls->generate('audit_log', ['tenant' => $tenant, ...$filter->parameters()]);
    }

    /**
     * The text of an action that web knows, else null: the action shows as it is.
     */
    private static function action(string $action): ?TranslatableInterface
    {
        return match ($action) {
            AuditEntry::CREATE => new TranslatableMessage('entry.action.create', domain: 'audit_log'),
            AuditEntry::UPDATE => new TranslatableMessage('entry.action.update', domain: 'audit_log'),
            AuditEntry::DELETE => new TranslatableMessage('entry.action.delete', domain: 'audit_log'),
            AuditEntry::ACCESS_DENIED => new TranslatableMessage('entry.action.access_denied', domain: 'audit_log'),
            AuditEntry::GRANT => new TranslatableMessage('entry.action.grant', domain: 'audit_log'),
            AuditEntry::REVOKE => new TranslatableMessage('entry.action.revoke', domain: 'audit_log'),
            AuditEntry::SENSITIVE_READ => new TranslatableMessage('entry.action.sensitive_read', domain: 'audit_log'),
            AuditEntry::READ => new TranslatableMessage('entry.action.read', domain: 'audit_log'),
            AuditEntry::TENANT_SWITCH => new TranslatableMessage('entry.action.tenant_switch', domain: 'audit_log'),
            default => null,
        };
    }

    /**
     * The name of a resource type that web knows, else null: the type shows as it is.
     */
    private static function resource(string $resourceType): ?TranslatableInterface
    {
        return match ($resourceType) {
            'identity.tenant' => new TranslatableMessage('entry.resource.identity_tenant', domain: 'audit_log'),
            'identity.membership' => new TranslatableMessage('entry.resource.identity_membership', domain: 'audit_log'),
            'identity.invitation' => new TranslatableMessage('entry.resource.identity_invitation', domain: 'audit_log'),
            'identity.group' => new TranslatableMessage('entry.resource.identity_group', domain: 'audit_log'),
            'identity.role' => new TranslatableMessage('entry.resource.identity_role', domain: 'audit_log'),
            'identity.role-assignment' => new TranslatableMessage('entry.resource.identity_role_assignment', domain: 'audit_log'),
            'identity.user' => new TranslatableMessage('entry.resource.identity_user', domain: 'audit_log'),
            'audit.entry' => new TranslatableMessage('entry.resource.audit_entry', domain: 'audit_log'),
            default => null,
        };
    }

    /**
     * The changed fields in the order of the values before and after, each value as text, null for a side without
     * the field.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     *
     * @return list<array{field: string, before: array{text: string, masked: bool}|null, after: array{text: string, masked: bool}|null}>
     */
    private static function changes(?array $before, ?array $after): array
    {
        $before ??= [];
        $after ??= [];
        $changes = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $field) {
            $changes[] = [
                'field' => $field,
                'before' => array_key_exists($field, $before) ? self::value($before[$field]) : null,
                'after' => array_key_exists($field, $after) ? self::value($after[$field]) : null,
            ];
        }

        return $changes;
    }

    /**
     * @return array{text: string, masked: bool}
     */
    private static function value(mixed $value): array
    {
        return [
            'text' => is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'masked' => AuditEntry::MASKED === $value,
        ];
    }
}
