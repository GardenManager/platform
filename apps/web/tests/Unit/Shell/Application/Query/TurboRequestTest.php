<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Shell\Application\Query;

use GardenManager\Web\Shell\Application\Query\TurboRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(TurboRequest::class)]
final class TurboRequestTest extends TestCase
{
    /**
     * @return iterable<string, array{Request, bool}>
     */
    public static function requests(): iterable
    {
        yield 'a page' => [self::request('GET', []), false];
        yield 'a visit of Turbo Drive' => [self::request('GET', ['HTTP_ACCEPT' => 'text/html, application/xhtml+xml', 'HTTP_X_TURBO_REQUEST_ID' => 'a1']), true];
        yield 'a prefetch of Turbo' => [self::request('GET', ['HTTP_X_TURBO_REQUEST_ID' => 'a1', 'HTTP_X_SEC_PURPOSE' => 'prefetch']), true];
        yield 'a prefetch of the browser' => [self::request('GET', ['HTTP_SEC_PURPOSE' => 'prefetch']), false];
        yield 'a form that the browser submits with GET' => [self::request('GET', ['HTTP_ACCEPT' => 'text/html, application/xhtml+xml']), false];
        yield 'a Turbo Frame' => [self::request('GET', ['HTTP_TURBO_FRAME' => 'garden-plant']), true];
        yield 'a blank Turbo-Frame header' => [self::request('GET', ['HTTP_TURBO_FRAME' => ' ']), false];
        yield 'a form that Turbo submits' => [self::request('POST', ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml']), true];
        yield 'a link with data-turbo-stream' => [self::request('GET', ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml']), true];
        yield 'a Live Component by its Accept' => [self::request('POST', ['HTTP_ACCEPT' => 'application/vnd.live-component+html']), true];
        yield 'a Live Component by its route' => [self::request('POST', [], ['_live_component' => 'DesignSystem:DataTable']), true];
    }

    #[DataProvider('requests')]
    public function testARequestOfTurboOrALiveComponentIsFetched(Request $request, bool $fetched): void
    {
        self::assertSame($fetched, TurboRequest::isFetched($request));
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function prefetches(): iterable
    {
        yield 'a page' => [[], false];
        yield 'a prefetch of Turbo' => [['HTTP_X_SEC_PURPOSE' => 'prefetch'], true];
        yield 'a prefetch of a speculation rule' => [['HTTP_SEC_PURPOSE' => 'prefetch;prerender'], true];
        yield 'another purpose' => [['HTTP_SEC_PURPOSE' => 'prerender'], false];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('prefetches')]
    public function testAPrefetchIsToldByItsPurpose(array $server, bool $prefetch): void
    {
        self::assertSame($prefetch, TurboRequest::isPrefetch(self::request('GET', $server)));
    }

    public function testTheFrameIsTheTrimmedHeader(): void
    {
        self::assertSame('garden-plant', TurboRequest::frame(self::request('GET', ['HTTP_TURBO_FRAME' => ' garden-plant '])));
        self::assertNull(TurboRequest::frame(self::request('GET', [])));
    }

    /**
     * @param array<string, string> $server
     * @param array<string, string> $attributes
     */
    private static function request(string $method, array $server, array $attributes = []): Request
    {
        $request = Request::create('https://app.test/plants', $method, server: $server);
        $request->attributes->add($attributes);

        return $request;
    }
}
