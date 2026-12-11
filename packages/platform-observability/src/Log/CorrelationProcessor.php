<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Log;

use GardenManager\Platform\Observability\Trace\TraceContext;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Adds the trace, span, tenant and principal of the work in progress to the extra fields of every record, null where
 * there is none. It keeps nothing between records: each one reads the current span and the security token, which the
 * kernel resets between the requests of a worker.
 */
final readonly class CorrelationProcessor implements ProcessorInterface
{
    public const string TRACE_ID = 'trace_id';
    public const string SPAN_ID = 'span_id';
    public const string TENANT_ID = 'tenant_id';
    public const string PRINCIPAL_ID = 'principal_id';
    public const array FIELDS = [self::TRACE_ID, self::SPAN_ID, self::TENANT_ID, self::PRINCIPAL_ID];

    public function __construct(
        private TraceContext $traceContext,
        private PrincipalIdSource $principalIds,
        private TenantIdSource $tenantIds,
    ) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        $traceParent = $this->traceContext->traceParent();
        $record->extra = [
            self::TRACE_ID => $traceParent?->traceId,
            self::SPAN_ID => $traceParent?->parentId,
            self::TENANT_ID => $this->tenantIds->tenantId(),
            self::PRINCIPAL_ID => $this->principalIds->principalId(),
        ] + $record->extra;

        return $record;
    }
}
