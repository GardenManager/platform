<?php

declare(strict_types=1);

namespace GardenManager\Audit\AuditLog\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\ProviderInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use DateTimeImmutable;
use DateTimeZone;
use GardenManager\Audit\AuditLog\Application\Query\ListAuditEntriesQuery;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditAction;
use GardenManager\Audit\AuditLog\Domain\Enum\AuditKind;
use GardenManager\Audit\AuditLog\Domain\ValueObject\AuditEntryFilter;
use GardenManager\Platform\Api\Pagination\InvalidCursor;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Tenancy\TenantContext;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints\DateTime;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * GET /v1/tenants/{tenantId}/audit-entries: a page of the audit log of the tenant of the URL, the first one or that of
 * the cursor, with the filters of the query string, which API Platform has validated one by one.
 *
 * @implements ProviderInterface<AuditEntriesResource>
 */
final readonly class AuditEntriesProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private TenantContext $tenant,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AuditEntriesResource
    {
        $value = static function (string $name) use ($operation): ?string {
            $value = $operation->getParameters()?->get($name, QueryParameter::class)?->getValue();

            return is_string($value) || is_int($value) ? (string) $value : null;
        };
        $cursor = $operation->getParameters()?->get('cursor', QueryParameter::class)?->getValue();
        $position = match (true) {
            is_string($cursor) => AuditEntryCursor::decode($cursor),
            is_array($cursor) => throw InvalidCursor::of('[]'),
            default => null,
        };
        $resourceId = $value('resourceId');
        $action = $value('action');
        $kind = $value('kind');

        return AuditEntriesResource::fromView($this->queries->ask(new ListAuditEntriesQuery(
            $this->principal->get(),
            $this->tenant->tenantId(),
            new AuditEntryFilter(
                $value('actor'),
                null === $action ? null : AuditAction::from($action),
                $value('resourceType'),
                null === $resourceId ? null : Uuid::fromString($resourceId),
                ...self::timeRange($value('from'), $value('to')),
                kind: null === $kind ? null : AuditKind::from($kind),
            ),
            $position?->after,
            $position?->before,
            (int) ($value('limit') ?? ListAuditEntriesQuery::DEFAULT_LIMIT),
        )));
    }

    /**
     * The instants of the range in UTC.
     *
     * @return array{from: DateTimeImmutable|null, to: DateTimeImmutable|null}
     *
     * @throws ValidationException when an instant does not exist or falls outside the years 1 to 9999 in UTC, or the
     *                             range does not end after it starts
     */
    private static function timeRange(?string $from, ?string $to): array
    {
        $violations = new ConstraintViolationList();
        $instant = static function (string $name, ?string $value) use ($violations): ?DateTimeImmutable {
            if (null === $value) {
                return null;
            }
            $instant = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value);
            $utc = false === $instant || false !== DateTimeImmutable::getLastErrors() ? null : $instant->setTimezone(new DateTimeZone('UTC'));
            if (null === $utc || (int) $utc->format('Y') < 1 || (int) $utc->format('Y') > 9999) {
                $violations->add(new ConstraintViolation('This value is not a valid datetime.', null, [], $value, $name, $value, code: DateTime::INVALID_DATE_ERROR));

                return null;
            }

            return $utc;
        };
        $range = ['from' => $instant('from', $from), 'to' => $instant('to', $to)];
        if (null !== $range['from'] && null !== $range['to'] && $range['from'] >= $range['to']) {
            $violations->add(new ConstraintViolation('The end of the time range must be after its start.', null, [], $to, 'to', $to, code: GreaterThan::TOO_LOW_ERROR));
        }
        if (0 !== $violations->count()) {
            throw new ValidationException($violations);
        }

        return $range;
    }
}
