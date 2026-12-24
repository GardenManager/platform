<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\BrowserSecurity\Infrastructure\Http;

use GardenManager\Web\Authentication\Application\Query\ProviderOrigins;
use GardenManager\Web\BrowserSecurity\Infrastructure\Http\ContentSecurityPolicy;
use GardenManager\Web\BrowserSecurity\Infrastructure\Http\SecurityHeaders;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[CoversClass(ContentSecurityPolicy::class)]
#[CoversClass(SecurityHeaders::class)]
final class SecurityHeadersTest extends TestCase
{
    public function testInReportOnlyModeBrowsersReportWhatThePolicyWouldRefuse(): void
    {
        $enforced = $this->answer(new Response(headers: ['Content-Type' => 'text/html']), reportOnly: false);
        $reported = $this->answer(new Response(headers: ['Content-Type' => 'text/html']), reportOnly: true);

        self::assertTrue($enforced->headers->has('Content-Security-Policy'));
        self::assertFalse($enforced->headers->has('Content-Security-Policy-Report-Only'));
        self::assertFalse($reported->headers->has('Content-Security-Policy'));
        self::assertSame($enforced->headers->get('Content-Security-Policy'), $reported->headers->get('Content-Security-Policy-Report-Only'));
    }

    public function testTheExceptionPageOfSymfonyInDevelopmentHasNoPolicy(): void
    {
        $exception = new Response(status: 500, headers: ['Content-Type' => 'text/html']);

        self::assertFalse($this->answer(clone $exception, exceptionPage: true)->headers->has('Content-Security-Policy'));
        self::assertTrue($this->answer(clone $exception, exceptionPage: true)->headers->has('X-Frame-Options'));
        self::assertTrue($this->answer(clone $exception)->headers->has('Content-Security-Policy'));
        self::assertTrue($this->answer(new Response(headers: ['Content-Type' => 'text/html']), exceptionPage: true)->headers->has('Content-Security-Policy'));
    }

    private function answer(Response $response, bool $reportOnly = false, bool $exceptionPage = false): Response
    {
        $origins = self::createStub(ProviderOrigins::class);
        $origins->method('all')->willReturn(['https://provider.example']);
        $urls = self::createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/csp-reports');
        $listener = new SecurityHeaders(new ContentSecurityPolicy($origins, $urls, $reportOnly), $exceptionPage);
        $listener(new ResponseEvent(self::createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $response));

        return $response;
    }
}
