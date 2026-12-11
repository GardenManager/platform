<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\Trace;

use GardenManager\Platform\Observability\Trace\RequestTraceContext;
use GardenManager\Platform\Observability\Trace\TraceParent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(RequestTraceContext::class)]
final class RequestTraceContextTest extends TestCase
{
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string INCOMING = '00-' . self::TRACE_ID . '-00f067aa0ba902b7-01';

    public function testContinuesTheTraceOfAValidIncomingHeaderWithANewParentIdAndItsState(): void
    {
        $context = new RequestTraceContext();

        $context->onKernelRequest($this->event(['traceparent' => self::INCOMING, 'tracestate' => 'vendor=value']));

        self::assertSame(self::TRACE_ID, $context->traceParent()->traceId);
        self::assertNotSame('00f067aa0ba902b7', $context->traceParent()->parentId);
        self::assertTrue($context->traceParent()->isSampled());
        self::assertSame('vendor=value', $context->traceState());
    }

    public function testJoinsSeveralTracestateHeaders(): void
    {
        $context = new RequestTraceContext();

        $context->onKernelRequest($this->event(['traceparent' => self::INCOMING, 'tracestate' => ['first=1', 'second=2']]));

        self::assertSame('first=1,second=2', $context->traceState());
    }

    /**
     * @return iterable<string, array{array<string, list<string>|string>}>
     */
    public static function requestsWithoutAValidTraceParent(): iterable
    {
        yield 'no header' => [[]];
        yield 'an invalid header, with a state' => [['traceparent' => 'invalid', 'tracestate' => 'vendor=value']];
        yield 'two headers' => [['traceparent' => [self::INCOMING, self::INCOMING]]];
    }

    /**
     * @param array<string, list<string>|string> $headers
     */
    #[DataProvider('requestsWithoutAValidTraceParent')]
    public function testStartsANewSampledTraceWithoutState(array $headers): void
    {
        $context = new RequestTraceContext();

        $context->onKernelRequest($this->event($headers));

        self::assertNotSame(self::TRACE_ID, $context->traceParent()->traceId);
        self::assertTrue($context->traceParent()->isSampled());
        self::assertNull($context->traceState());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function statesNotPassedOn(): iterable
    {
        yield 'too long' => [str_repeat('a', RequestTraceContext::MAX_STATE_LENGTH + 1)];
        yield 'not printable' => ["vendor=\x01"];
        yield 'blank' => [' , '];
    }

    #[DataProvider('statesNotPassedOn')]
    public function testDropsAStateThatIsNotPassedOn(string $state): void
    {
        $context = new RequestTraceContext();

        $context->onKernelRequest($this->event(['traceparent' => self::INCOMING, 'tracestate' => $state]));

        self::assertSame(self::TRACE_ID, $context->traceParent()->traceId);
        self::assertNull($context->traceState());
    }

    public function testASubRequestKeepsTheContextOfTheMainRequest(): void
    {
        $context = new RequestTraceContext();
        $context->onKernelRequest($this->event(['traceparent' => self::INCOMING]));
        $main = $context->traceParent();

        $context->onKernelRequest($this->event([], HttpKernelInterface::SUB_REQUEST));

        self::assertSame($main, $context->traceParent());
    }

    public function testOutsideARequestItIsANewTraceThatStaysTheSameUntilReset(): void
    {
        $context = new RequestTraceContext();
        $first = $context->traceParent();

        self::assertSame($first, $context->traceParent());
        self::assertNull($context->traceState());

        $context->reset();
        self::assertNotSame($first->traceId, $context->traceParent()->traceId);
    }

    public function testResetForgetsTheTraceOfTheLastRequest(): void
    {
        $context = new RequestTraceContext();
        $context->onKernelRequest($this->event(['traceparent' => self::INCOMING, 'tracestate' => 'vendor=value']));

        $context->reset();

        self::assertNotSame(self::TRACE_ID, $context->traceParent()->traceId);
        self::assertNull($context->traceState());
        self::assertNotNull(TraceParent::fromHeader($context->traceParent()->toHeader()));
    }

    /**
     * @param array<string, list<string>|string> $headers
     */
    private function event(array $headers, int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        $request = Request::create('https://app.test/');
        foreach ($headers as $name => $values) {
            $request->headers->set($name, $values);
        }

        return new RequestEvent(self::createStub(HttpKernelInterface::class), $request, $type);
    }
}
