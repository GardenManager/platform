<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\Trace;

use GardenManager\Platform\Observability\Trace\TraceParent;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(TraceParent::class)]
final class TraceParentTest extends TestCase
{
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string PARENT_ID = '00f067aa0ba902b7';

    public function testReadsAndWritesTheHeaderOfTheSpecification(): void
    {
        $header = '00-' . self::TRACE_ID . '-' . self::PARENT_ID . '-01';

        $traceParent = TraceParent::fromHeader($header);

        self::assertNotNull($traceParent);
        self::assertSame(self::TRACE_ID, $traceParent->traceId);
        self::assertSame(self::PARENT_ID, $traceParent->parentId);
        self::assertSame(1, $traceParent->flags);
        self::assertTrue($traceParent->isSampled());
        self::assertSame($header, $traceParent->toHeader());
    }

    public function testReadsALaterVersionAsVersion00(): void
    {
        $traceParent = TraceParent::fromHeader('cc-' . self::TRACE_ID . '-' . self::PARENT_ID . '-00-what-comes-later');

        self::assertNotNull($traceParent);
        self::assertSame('00-' . self::TRACE_ID . '-' . self::PARENT_ID . '-00', $traceParent->toHeader());
        self::assertFalse($traceParent->isSampled());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidHeaders(): iterable
    {
        yield 'empty' => [''];
        yield 'version ff' => ['ff-' . self::TRACE_ID . '-' . self::PARENT_ID . '-01'];
        yield 'version 00 with more fields' => ['00-' . self::TRACE_ID . '-' . self::PARENT_ID . '-01-extra'];
        yield 'a later version without a dash after the flags' => ['01-' . self::TRACE_ID . '-' . self::PARENT_ID . '-01extra'];
        yield 'an all-zero trace id' => ['00-00000000000000000000000000000000-' . self::PARENT_ID . '-01'];
        yield 'an all-zero parent id' => ['00-' . self::TRACE_ID . '-0000000000000000-01'];
        yield 'uppercase digits' => ['00-' . strtoupper(self::TRACE_ID) . '-' . self::PARENT_ID . '-01'];
        yield 'a short trace id' => ['00-' . substr(self::TRACE_ID, 1) . '-' . self::PARENT_ID . '-01'];
        yield 'a short parent id' => ['00-' . self::TRACE_ID . '-' . substr(self::PARENT_ID, 1) . '-01'];
        yield 'no flags' => ['00-' . self::TRACE_ID . '-' . self::PARENT_ID];
        yield 'other separators' => ['00_' . self::TRACE_ID . '_' . self::PARENT_ID . '_01'];
    }

    #[DataProvider('invalidHeaders')]
    public function testAnInvalidHeaderHasNoTraceContext(string $header): void
    {
        self::assertNull(TraceParent::fromHeader($header));
    }

    public function testANewTraceIsSampledAndRandom(): void
    {
        $first = TraceParent::newTrace();
        $second = TraceParent::newTrace();

        self::assertMatchesRegularExpression('/^00-[0-9a-f]{32}-[0-9a-f]{16}-01$/', $first->toHeader());
        self::assertNotSame($first->traceId, $second->traceId);
        self::assertNotSame($first->parentId, $second->parentId);
    }

    public function testAChildKeepsTheTraceAndTheSampledFlagWithANewParentId(): void
    {
        $parent = new TraceParent(self::TRACE_ID, self::PARENT_ID, 0x03);

        $child = $parent->child();

        self::assertSame(self::TRACE_ID, $child->traceId);
        self::assertNotSame(self::PARENT_ID, $child->parentId);
        self::assertSame(TraceParent::SAMPLED, $child->flags);
        self::assertSame(0, new TraceParent(self::TRACE_ID, self::PARENT_ID, 0x02)->child()->flags);
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function invalidParts(): iterable
    {
        yield 'a trace id that is not hexadecimal' => ['g' . substr(self::TRACE_ID, 1), self::PARENT_ID, 1];
        yield 'an all-zero parent id' => [self::TRACE_ID, '0000000000000000', 1];
        yield 'flags above a byte' => [self::TRACE_ID, self::PARENT_ID, 256];
    }

    #[DataProvider('invalidParts')]
    public function testRefusesInvalidParts(string $traceId, string $parentId, int $flags): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TraceParent($traceId, $parentId, $flags);
    }
}
