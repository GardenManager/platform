<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Harness;

use GardenManager\E2e\SliceTrace;
use GardenManager\E2e\Trace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The checks of the vertical slice test over traces as the Jaeger query API answers them.
 *
 * A span is given by its service, kind, name, parent and event id, or the URL of a call in place of the event id.
 *
 * @phpstan-type SpanSpec array{string, string, string, ?string, ?string}
 */
final class SliceTraceTest extends TestCase
{
    private const string TRACE = '0af7651916cd43dd8448eb211c80319c';
    private const string TENANT_EVENT = '01M9ZS3ZEN0000000000000001';
    private const string MEMBERSHIP_EVENT = '01M9ZS3ZEN0000000000000002';

    public function testTheTraceOfTheSliceHasNoGap(): void
    {
        self::assertSame([], SliceTrace::gaps(self::trace(self::slice())));
    }

    public function testAnEventSentAgainAndDeliveredAgainStillShowsTheSlice(): void
    {
        $spans = self::slice();
        $spans['send-tenant-failed'] = ['identity', 'producer', 'send audit.events.v1', 'identity-request', self::TENANT_EVENT];
        $spans['process-tenant-again'] = ['audit', 'consumer', 'process audit.events.v1', 'identity-request', self::TENANT_EVENT];

        self::assertSame([], SliceTrace::gaps(self::trace($spans)));
    }

    /**
     * @param list<string>             $without the spans the trace lacks
     * @param array<string, SpanSpec>  $with    the spans the trace holds instead or besides
     */
    #[DataProvider('gaps')]
    public function testAStepMissingFromTheTraceIsAGap(array $without, array $with, string $gap): void
    {
        $gaps = SliceTrace::gaps(self::trace($with + array_diff_key(self::slice(), array_flip($without))));

        self::assertNotSame([], array_filter($gaps, static fn(string $line): bool => str_contains($line, $gap)), sprintf('%s is not among the gaps: %s', $gap, implode('; ', $gaps)));
    }

    /**
     * @return iterable<string, array{list<string>, array<string, SpanSpec>, string}>
     */
    public static function gaps(): iterable
    {
        yield 'no producer span' => [['send-tenant', 'send-membership'], [], 'are not those of the producer spans "send audit.events.v1" of identity, []'];
        yield 'no producer span of one event' => [['send-membership'], [], 'are not those of the producer spans'];
        yield 'no consumer span' => [
            ['process-tenant', 'process-membership', 'dispatch-tenant', 'insert-tenant', 'insert-membership'],
            [],
            'no consumer span "process audit.events.v1" of audit',
        ];
        yield 'no entry recorded' => [['insert-tenant'], [], 'no span "INSERT audit_entry" of audit below a consumer span of the event ' . self::TENANT_EVENT];
        yield 'an entry recorded outside the consumer span' => [
            [],
            ['insert-membership' => ['audit', 'client', 'INSERT audit_entry', 'identity-request', null]],
            'no span "INSERT audit_entry" of audit below a consumer span of the event ' . self::MEMBERSHIP_EVENT,
        ];
        yield 'a producer span outside the request of identity' => [
            [],
            ['send-tenant' => ['identity', 'producer', 'send audit.events.v1', 'web-request', self::TENANT_EVENT]],
            'is below no request and no activity of identity',
        ];
        yield 'a consumer span without a parent' => [
            [],
            ['process-membership' => ['audit', 'consumer', 'process audit.events.v1', null, self::MEMBERSHIP_EVENT]],
            'is below no request and no activity of identity',
        ];
        yield 'no request of web' => [['web-request'], [], 'is no call of the request of web that started the trace'];
        yield 'a request of web inside another trace' => [
            [],
            ['web-request' => ['web', 'server', 'POST tenancy_tenant_create', 'elsewhere', null]],
            'is no call of the request of web that started the trace',
        ];
        yield 'events of two requests of identity' => [
            [],
            [
                'identity-request-2' => ['identity', 'server', 'POST _api_/organizations/{organizationId}/tenants_post', 'web-call', null],
                'send-membership' => ['identity', 'producer', 'send audit.events.v1', 'identity-request-2', self::MEMBERSHIP_EVENT],
            ],
            'the events come from 2 requests of identity',
        ];
        yield 'no start of the workflow' => [['start'], [], 'no span "start tenant-provisioning" of identity below the request'];
        yield 'no workflow' => [['workflow'], [], '0 spans "workflow tenant-provisioning" of identity'];
        yield 'a workflow recorded twice' => [
            [],
            ['workflow-again' => ['identity', 'internal', 'workflow tenant-provisioning', 'identity-request', null]],
            '2 spans "workflow tenant-provisioning" of identity',
        ];
        yield 'a workflow outside the request' => [
            [],
            ['workflow' => ['identity', 'internal', 'workflow tenant-provisioning', 'web-request', null]],
            '1 spans "workflow tenant-provisioning" of identity, not one below the request',
        ];
        yield 'no activity' => [['create-default-roles'], [], 'no span of the activity create-default-roles below that of the workflow'];
        yield 'an activity outside the workflow' => [
            [],
            ['create-owner' => ['identity', 'consumer', 'run tenant-provisioning.create-owner', 'identity-request', null]],
            'no span of the activity create-owner below that of the workflow',
        ];
        yield 'no write to OpenFGA' => [['write-tuples'], [], 'no write to OpenFGA below the activity grant-access'];
        yield 'no event of the activation' => [
            [],
            [
                'send-membership' => ['identity', 'producer', 'send audit.events.v1', 'identity-request', self::MEMBERSHIP_EVENT],
                'process-membership' => ['audit', 'consumer', 'process audit.events.v1', 'identity-request', self::MEMBERSHIP_EVENT],
            ],
            'no audit event of the activity activate',
        ];
    }

    public function testASpanOfAnotherTraceIsAGap(): void
    {
        $trace = self::trace(self::slice(), ['insert-tenant' => 'ffffffffffffffffffffffffffffffff']);

        self::assertContains('audit client span insert-tenant "INSERT audit_entry" belongs to the trace ffffffffffffffffffffffffffffffff', SliceTrace::gaps($trace));
    }

    /**
     * The spans of the creation of a tenant, by id.
     *
     * @return array<string, SpanSpec>
     */
    private static function slice(): array
    {
        return [
            'web-request' => ['web', 'server', 'POST tenancy_tenant_create', null, null],
            'web-call' => ['web', 'client', 'POST', 'web-request', null],
            'identity-request' => ['identity', 'server', 'POST _api_/organizations/{organizationId}/tenants_post', 'web-call', null],
            'send-tenant' => ['identity', 'producer', 'send audit.events.v1', 'identity-request', self::TENANT_EVENT],
            'send-membership' => ['identity', 'producer', 'send audit.events.v1', 'activate', self::MEMBERSHIP_EVENT],
            'process-tenant' => ['audit', 'consumer', 'process audit.events.v1', 'identity-request', self::TENANT_EVENT],
            'dispatch-tenant' => ['audit', 'producer', 'DISPATCH RecordAuditEntryCommand', 'process-tenant', null],
            'insert-tenant' => ['audit', 'client', 'INSERT audit_entry', 'dispatch-tenant', null],
            'process-membership' => ['audit', 'consumer', 'process audit.events.v1', 'activate', self::MEMBERSHIP_EVENT],
            'insert-membership' => ['audit', 'client', 'INSERT audit_entry', 'process-membership', null],
            'start' => ['identity', 'producer', 'start tenant-provisioning', 'identity-request', null],
            'workflow' => ['identity', 'internal', 'workflow tenant-provisioning', 'identity-request', null],
            'create-owner' => ['identity', 'consumer', 'run tenant-provisioning.create-owner', 'workflow', null],
            'grant-access' => ['identity', 'consumer', 'run tenant-provisioning.grant-access', 'workflow', null],
            'grant-access-dispatch' => ['identity', 'producer', 'DISPATCH GrantTenantAccessCommand', 'grant-access', null],
            'write-tuples' => ['identity', 'client', 'POST', 'grant-access-dispatch', 'http://openfga:8080/stores/01M9ZS3ZEN/write'],
            'create-default-roles' => ['identity', 'consumer', 'run tenant-provisioning.create-default-roles', 'workflow', null],
            'activate' => ['identity', 'consumer', 'run tenant-provisioning.activate', 'workflow', null],
        ];
    }

    /**
     * The trace of $spans as the Jaeger query API answers it, a span of $elsewhere in the trace it names.
     *
     * @param array<string, SpanSpec> $spans
     * @param array<string, string>   $elsewhere
     */
    private static function trace(array $spans, array $elsewhere = []): Trace
    {
        $processes = [];
        $data = [];
        foreach ($spans as $id => [$service, $kind, $name, $parent, $event]) {
            $processes[$service] = ['serviceName' => $service, 'tags' => []];
            $tags = [['key' => 'span.kind', 'type' => 'string', 'value' => $kind]];
            if (null !== $event) {
                $tags[] = ['key' => str_starts_with($event, 'http') ? 'url.full' : 'cloudevents.event_id', 'type' => 'string', 'value' => $event];
            }
            $traceId = $elsewhere[$id] ?? self::TRACE;
            $data[] = [
                'traceID' => $traceId,
                'spanID' => $id,
                'operationName' => $name,
                'references' => null === $parent ? [] : [['refType' => 'CHILD_OF', 'traceID' => $traceId, 'spanID' => $parent]],
                'processID' => $service,
                'tags' => $tags,
            ];
        }

        return Trace::fromJaeger(self::TRACE, json_encode(['data' => [['traceID' => self::TRACE, 'spans' => $data, 'processes' => $processes]]], JSON_THROW_ON_ERROR));
    }
}
