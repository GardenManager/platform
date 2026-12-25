<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\BrowserSecurity\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Web\BrowserSecurity\Infrastructure\Http\ReportController;
use GardenManager\Web\BrowserSecurity\Infrastructure\Report\ReportLimit;
use GardenManager\Web\BrowserSecurity\Infrastructure\Report\ReportMetrics;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * The reports of browsers about the Content Security Policy.
 */
#[CoversClass(ReportController::class)]
#[CoversClass(ReportLimit::class)]
#[CoversClass(ReportMetrics::class)]
final class ReportControllerTest extends WebTestCase
{
    private const string URL = 'https://app.gm.localtest.me/csp-reports';
    private const string LOGGED = 'A browser reported a violation of the Content Security Policy: script-src-elem against inline on https://app.gm.localtest.me/t/01JZ';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        StubOidcProvider::start('3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77', 'Alice Example');
        Clock::set(new MockClock('2026-12-24 12:00:30'));
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        Valkey::connect()->del($this->key());
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testAReportIsAWarningWithoutTheQueryOfItsUrlsAndStartsNoSession(): void
    {
        $this->report();

        self::assertResponseStatusCodeSame(204);
        self::assertFalse($this->browser->getResponse()->headers->has('Set-Cookie'));
        self::assertSame([self::LOGGED], CapturedLog::messages('warning'));
        self::assertStringNotContainsString('hidden', CapturedLog::output());
    }

    public function testTheLogHoldsALimitedNumberOfReportsPerMinuteAndTheMetricCountsThemAll(): void
    {
        Valkey::connect()->set($this->key(), (string) (ReportLimit::PER_MINUTE - 2));

        $metrics = RecordedMetrics::startInRequestWorker();
        try {
            for ($report = 0; $report < 5; ++$report) {
                $this->report();
                self::assertResponseStatusCodeSame(204);
            }
            $counted = $metrics->values(ReportMetrics::REPORTS);
        } finally {
            $metrics->stop();
        }

        self::assertSame(
            [self::LOGGED, self::LOGGED, 'The log holds no further violation report of this minute; the metric csp.reports counts them.'],
            CapturedLog::messages('warning'),
        );
        self::assertSame(5, array_sum($counted));
    }

    public function testWithoutValkeyAReportIsOnlyCounted(): void
    {
        $away = RedisAdapter::createConnection('redis://127.0.0.1:1', ['lazy' => true]);
        self::getContainer()->set('Redis', $away);

        $this->report();

        self::assertResponseStatusCodeSame(204);
        self::assertSame([], CapturedLog::messages('warning'));
    }

    public function testWhatIsNoReportOrTooLongIsRefusedWithoutALine(): void
    {
        $this->browser->request('POST', self::URL, content: '{"csp-report": []}');
        self::assertResponseStatusCodeSame(400);
        $this->browser->request('POST', self::URL, content: str_repeat(' ', ReportController::MAX_BYTES + 1));
        self::assertResponseStatusCodeSame(413);

        self::assertSame([], CapturedLog::messages('warning'));
        self::assertSame(0, Valkey::count($this->key()));
    }

    private function report(): void
    {
        $this->browser->request('POST', self::URL, server: ['CONTENT_TYPE' => 'application/csp-report'], content: json_encode(['csp-report' => [
            'document-uri' => 'https://app.gm.localtest.me/t/01JZ?search=hidden',
            'effective-directive' => 'script-src-elem',
            'blocked-uri' => 'inline',
            'disposition' => 'enforce',
        ]], JSON_THROW_ON_ERROR));
    }

    private function key(): string
    {
        return ReportLimit::PREFIX . intdiv(Clock::get()->now()->getTimestamp(), 60);
    }
}
