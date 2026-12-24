<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use GardenManager\Audit\AuditLog\Application\Query\ListAuditEntriesQuery;
use GardenManager\Audit\AuditLog\Application\View\AuditEntriesView;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditKind;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A page of the audit log of the tenant of the URL, newest first by the time of the change, with the opaque cursors of
 * the next, older, and the previous, newer, page, null at the ends.
 */
#[ApiResource(
    shortName: 'AuditEntries',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/audit-entries',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            description: 'A page of the audit log of the tenant that matches every filter given, newest first by the time of the change.',
            provider: AuditEntriesProvider::class,
            parameters: [
                'actor' => new QueryParameter(
                    schema: ['type' => 'string', 'pattern' => self::ACTOR, 'maxLength' => 255],
                    description: 'Only the changes of this principal: user:<principal id> or service:<name>.',
                    required: false,
                    constraints: [new Assert\Sequentially([new Assert\NotBlank(allowNull: true), new Assert\Length(max: 255), new Assert\Regex(self::ACTOR_REGEX)])],
                ),
                'action' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => self::ACTIONS],
                    description: 'Only the entries of this action: a change, a denied request, a grant or revocation of a relation, or a read, sensitive-read for one that is recorded for certain and read for one that may be lost.',
                    required: false,
                    constraints: [new Assert\Choice(choices: self::ACTIONS)],
                ),
                'kind' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => self::KINDS],
                    description: 'read for the reads only, change for every other entry; all of them without it.',
                    required: false,
                    constraints: [new Assert\Choice(choices: self::KINDS)],
                ),
                'resourceType' => new QueryParameter(
                    schema: ['type' => 'string', 'pattern' => self::RESOURCE_TYPE, 'maxLength' => 255],
                    description: 'Only the changes of resources of this type, <service>.<resource>, such as identity.tenant.',
                    required: false,
                    constraints: [new Assert\Sequentially([new Assert\NotBlank(allowNull: true), new Assert\Length(max: 255), new Assert\Regex(self::RESOURCE_TYPE_REGEX)])],
                ),
                'resourceId' => new QueryParameter(
                    schema: ['type' => 'string', 'pattern' => self::RESOURCE_ID],
                    description: 'Only the changes of the resource with this id, a ULID or a UUID.',
                    required: false,
                    constraints: [new Assert\Sequentially([new Assert\NotBlank(allowNull: true), new Assert\Regex(self::RESOURCE_ID_REGEX)])],
                ),
                'from' => new QueryParameter(
                    schema: ['type' => 'string', 'format' => 'date-time', 'pattern' => self::INSTANT],
                    description: 'Only the changes from this instant on, RFC 3339 to the second, in the years 1 to 9999 in UTC.',
                    required: false,
                    constraints: [new Assert\Sequentially([new Assert\NotBlank(allowNull: true), new Assert\Regex(self::INSTANT_REGEX)])],
                ),
                'to' => new QueryParameter(
                    schema: ['type' => 'string', 'format' => 'date-time', 'pattern' => self::INSTANT],
                    description: 'Only the changes before this instant, RFC 3339 to the second, in the years 1 to 9999 in UTC; after from.',
                    required: false,
                    constraints: [new Assert\Sequentially([new Assert\NotBlank(allowNull: true), new Assert\Regex(self::INSTANT_REGEX)])],
                ),
                'limit' => new QueryParameter(
                    schema: ['type' => 'integer', 'minimum' => 1, 'maximum' => ListAuditEntriesQuery::MAX_LIMIT, 'default' => ListAuditEntriesQuery::DEFAULT_LIMIT],
                    description: 'The most entries of a page.',
                    required: false,
                    constraints: [new Assert\Sequentially([
                        new Assert\Regex('/^[0-9]{1,3}$/D'),
                        new Assert\Range(min: 1, max: ListAuditEntriesQuery::MAX_LIMIT),
                    ])],
                ),
                'cursor' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'The next or previous cursor of a page, with the same filters; the first page without it.',
                    required: false,
                ),
            ],
            strictQueryParameterValidation: true,
            extraProperties: [
                'problems' => [400],
                'audit' => new RouteAudit(AuditClassification::SensitiveRead, 'audit.entry', filters: ['actor', 'action', 'kind', 'resourceType', 'resourceId', 'from', 'to']),
            ],
            name: 'audit_entries',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class AuditEntriesResource implements ReportsRead
{
    public const string ACTOR = '^(user:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|service:[a-z][a-z0-9-]*)$';
    public const string RESOURCE_TYPE = '^[a-z][a-z0-9-]*[.][a-z][a-z0-9-]*$';
    public const string RESOURCE_ID = '^([0-7][0-9A-HJKMNP-TV-Z]{25}|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$';
    public const string INSTANT = '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(Z|[+-]([01][0-9]|2[0-3]):[0-5][0-9])$';
    private const string ACTOR_REGEX = '/' . self::ACTOR . '/D';
    private const string RESOURCE_TYPE_REGEX = '/' . self::RESOURCE_TYPE . '/D';
    private const string RESOURCE_ID_REGEX = '/' . self::RESOURCE_ID . '/D';
    private const string INSTANT_REGEX = '/' . self::INSTANT . '/D';
    private const array ACTIONS = [
        AuditAction::Create->value,
        AuditAction::Update->value,
        AuditAction::Delete->value,
        AuditAction::AccessDenied->value,
        AuditAction::Grant->value,
        AuditAction::Revoke->value,
        AuditAction::SensitiveRead->value,
        AuditAction::Read->value,
    ];
    private const array KINDS = [AuditKind::Change->value, AuditKind::Read->value];

    /**
     * @param list<AuditEntryResource> $items
     */
    public function __construct(
        #[ApiProperty(required: true, schema: [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string', 'pattern' => '^[0-7][0-9A-HJKMNP-TV-Z]{25}$'],
                    'occurredAt' => ['type' => 'string', 'format' => 'date-time', 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$'],
                    'actor' => ['type' => 'string'],
                    'onBehalfOf' => ['type' => ['string', 'null']],
                    'action' => ['type' => 'string', 'enum' => self::ACTIONS],
                    'resourceType' => ['type' => 'string'],
                    'resourceId' => ['type' => ['string', 'null'], 'format' => 'uuid', 'description' => 'The one resource, null for the read of a list.'],
                    'before' => ['type' => ['object', 'null']],
                    'after' => ['type' => ['object', 'null']],
                    'traceId' => ['type' => 'string', 'pattern' => '^[0-9a-f]{32}$'],
                ],
                'required' => ['id', 'occurredAt', 'actor', 'onBehalfOf', 'action', 'resourceType', 'resourceId', 'before', 'after', 'traceId'],
                'additionalProperties' => false,
            ],
        ])]
        public array $items,
        #[ApiProperty(required: true)]
        public ?string $next,
        #[ApiProperty(required: true)]
        public ?string $previous,
    ) {}

    public function readIds(): array
    {
        return array_map(static fn(AuditEntryResource $entry): Ulid => Ulid::fromString($entry->id), $this->items);
    }

    public static function fromView(AuditEntriesView $view): self
    {
        return new self(
            array_map(AuditEntryResource::fromView(...), $view->items),
            null === $view->nextAfter ? null : AuditEntryCursor::after($view->nextAfter),
            null === $view->previousBefore ? null : AuditEntryCursor::before($view->previousBefore),
        );
    }
}
