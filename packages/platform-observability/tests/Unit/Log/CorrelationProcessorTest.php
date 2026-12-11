<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\Log;

use DateTimeImmutable;
use GardenManager\Platform\Observability\Log\CorrelationProcessor;
use GardenManager\Platform\Observability\Log\NoTenant;
use GardenManager\Platform\Observability\Log\SecurityTokenPrincipalId;
use GardenManager\Platform\Observability\Log\TenantIdSource;
use GardenManager\Platform\Observability\Trace\CurrentSpanTraceContext;
use Monolog\Level;
use Monolog\LogRecord;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

#[CoversClass(CorrelationProcessor::class)]
#[CoversClass(SecurityTokenPrincipalId::class)]
#[CoversClass(NoTenant::class)]
final class CorrelationProcessorTest extends TestCase
{
    private const string PRINCIPAL_ID = 'fe217bf0-b015-58f6-9a73-8385a26fd1e8';

    public function testUntracedUnauthenticatedWorkHasTheFourFieldsAsNull(): void
    {
        $record = $this->processor(new TokenStorage())($this->record());

        self::assertSame(['trace_id' => null, 'span_id' => null, 'tenant_id' => null, 'principal_id' => null, 'kept' => true], $record->extra);
    }

    public function testTheCurrentSpanTheSecurityTokenAndTheTenantAreAdded(): void
    {
        $tracerProvider = new TracerProvider();
        $scope = Configurator::create()->withTracerProvider($tracerProvider)->activate();
        $span = $tracerProvider->getTracer('test')->spanBuilder('GET')->startSpan();
        $spanScope = $span->storeInContext(Context::getCurrent())->activate();
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser(strtoupper(self::PRINCIPAL_ID), null), 'main'));
        $tenant = new class implements TenantIdSource {
            public function tenantId(): string
            {
                return '01JF0000000000000000000000';
            }
        };

        try {
            $record = $this->processor($tokens, $tenant)($this->record());
        } finally {
            $spanScope->detach();
            $span->end();
            $scope->detach();
        }

        self::assertSame($span->getContext()->getTraceId(), $record->extra['trace_id'] ?? 'missing');
        self::assertSame($span->getContext()->getSpanId(), $record->extra['span_id'] ?? 'missing');
        self::assertSame('01JF0000000000000000000000', $record->extra['tenant_id'] ?? 'missing');
        self::assertSame(self::PRINCIPAL_ID, $record->extra['principal_id'] ?? 'missing');
    }

    public function testAUserIdentifierThatIsNoPrincipalIdIsNotOne(): void
    {
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('alice', null), 'main'));

        $record = $this->processor($tokens)($this->record());
        self::assertArrayHasKey('principal_id', $record->extra);
        self::assertNull($record->extra['principal_id']);
        self::assertNull(new SecurityTokenPrincipalId()->principalId());
    }

    public function testEachRecordReadsTheTokenOfItsOwnTime(): void
    {
        $tokens = new TokenStorage();
        $processor = $this->processor($tokens);
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser(self::PRINCIPAL_ID, null), 'main'));
        $first = $processor($this->record());
        $tokens->reset();

        $second = $processor($this->record());

        self::assertSame(self::PRINCIPAL_ID, $first->extra['principal_id'] ?? 'missing');
        self::assertArrayHasKey('principal_id', $second->extra);
        self::assertNull($second->extra['principal_id']);
    }

    private function processor(TokenStorage $tokens, TenantIdSource $tenants = new NoTenant()): CorrelationProcessor
    {
        return new CorrelationProcessor(new CurrentSpanTraceContext(), new SecurityTokenPrincipalId($tokens), $tenants);
    }

    private function record(): LogRecord
    {
        return new LogRecord(new DateTimeImmutable(), 'app', Level::Info, 'message', extra: ['kept' => true]);
    }
}
