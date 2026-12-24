<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\BrowserSecurity\Infrastructure\Http;

use GardenManager\Web\Authentication\Application\Query\ProviderOrigins;
use GardenManager\Web\BrowserSecurity\Infrastructure\Http\ContentSecurityPolicy;
use GardenManager\Web\BrowserSecurity\Infrastructure\Http\SecurityHeaders;
use GardenManager\Web\Error\Application\Query\ExceptionPage;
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
        // The template that failed had used the nonce in its head already.
        $request = new Request(attributes: ['_csp_nonce' => 'abc']);
        ExceptionPage::mark($request);
        $exception = new Response(status: 500, headers: ['Content-Type' => 'text/html']);

        self::assertTrue($this->answer(clone $exception)->headers->has('Content-Security-Policy'));
        $answer = $this->answer($exception, request: $request);
        self::assertFalse($answer->headers->has('Content-Security-Policy'));
        self::assertTrue($answer->headers->has('X-Frame-Options'));
    }

    private function answer(Response $response, bool $reportOnly = false, Request $request = new Request()): Response
    {
        $origins = self::createStub(ProviderOrigins::class);
        $origins->method('all')->willReturn(['https://provider.example']);
        $urls = self::createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/csp-reports');
        $listener = new SecurityHeaders(new ContentSecurityPolicy($origins, $urls, $reportOnly));
        $listener(new ResponseEvent(self::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));

        return $response;
    }
}
