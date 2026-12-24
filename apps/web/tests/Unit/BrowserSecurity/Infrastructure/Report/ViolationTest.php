<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\BrowserSecurity\Infrastructure\Report;

use GardenManager\Web\BrowserSecurity\Infrastructure\Report\Violation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Violation::class)]
final class ViolationTest extends TestCase
{
    public function testItHoldsWhatTheBrowserReportedWithoutUsersQueriesAndFragments(): void
    {
        $violation = self::violation([
            'document-uri' => 'https://app.example/t/01JZ/members?search=Robin#top',
            'violated-directive' => 'script-src-elem',
            'effective-directive' => 'script-src-elem',
            'blocked-uri' => 'https://user:secret@evil.example:8443/x.js?token=abc',
            'source-file' => 'https://app.example/assets/app.js?v=1',
            'line-number' => 7,
            'disposition' => 'report',
        ]);

        self::assertNotNull($violation);
        self::assertSame(
            ['script-src-elem', 'https://evil.example:8443/x.js', 'https://app.example/t/01JZ/members', 'https://app.example/assets/app.js', 7, false],
            [$violation->directive, $violation->blocked, $violation->page, $violation->source, $violation->line, $violation->enforced],
        );
    }

    public function testAnOldBrowserNamesTheDirectiveWithItsSources(): void
    {
        $violation = self::violation(['document-uri' => 'https://app.example/', 'violated-directive' => "img-src 'self'", 'blocked-uri' => 'data']);

        self::assertNotNull($violation);
        self::assertSame(['img-src', 'data', true], [$violation->directive, $violation->blocked, $violation->enforced]);
    }

    public function testALongUrlIsCut(): void
    {
        $violation = self::violation(['document-uri' => 'https://app.example/' . str_repeat('a', 5000), 'effective-directive' => 'img-src', 'blocked-uri' => 'inline']);

        self::assertSame(300, strlen($violation->page ?? ''));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function noReports(): iterable
    {
        yield 'no JSON' => ['csp-report'];
        yield 'no object' => ['7'];
        yield 'no report' => ['{"csp-report": "inline"}'];
        yield 'no directive' => ['{"csp-report": {"document-uri": "https://app.example/", "blocked-uri": "inline"}}'];
        yield 'a directive that is none' => ['{"csp-report": {"document-uri": "https://app.example/", "blocked-uri": "inline", "effective-directive": "<b>\n"}}'];
        yield 'no page' => ['{"csp-report": {"document-uri": 7, "blocked-uri": "inline", "effective-directive": "img-src"}}'];
        yield 'a blocked URL that is none' => ['{"csp-report": {"document-uri": "https://app.example/", "blocked-uri": "A b", "effective-directive": "img-src"}}'];
    }

    #[DataProvider('noReports')]
    public function testAnythingElseIsNoViolation(string $json): void
    {
        self::assertNull(Violation::fromReport($json));
    }

    /**
     * @param array<string, int|string> $report
     */
    private static function violation(array $report): ?Violation
    {
        return Violation::fromReport(json_encode(['csp-report' => $report], JSON_THROW_ON_ERROR));
    }
}
