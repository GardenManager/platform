<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\BrowserSecurity\Infrastructure\Http;

use GardenManager\Web\BrowserSecurity\Infrastructure\Http\ContentSecurityPolicy;
use GardenManager\Web\BrowserSecurity\Infrastructure\Http\ScriptNonce;
use GardenManager\Web\BrowserSecurity\Infrastructure\Http\SecurityHeaders;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The security headers of the answers of web, on one kernel that serves several requests as a worker does. The browser
 * suite checks the session cookie, which the mock session storage of the tests replaces, and the policy in a browser.
 */
#[CoversClass(ContentSecurityPolicy::class)]
#[CoversClass(ScriptNonce::class)]
#[CoversClass(SecurityHeaders::class)]
final class SecurityHeadersTest extends WebTestCase
{
    use SignsIn;

    private const string FEATURES = 'accelerometer=(), bluetooth=(), camera=(), clipboard-read=(), display-capture=(), geolocation=(), gyroscope=(), hid=(), idle-detection=(), local-fonts=(), magnetometer=(), microphone=(), midi=(), payment=(), publickey-credentials-create=(), publickey-credentials-get=(), screen-wake-lock=(), serial=(), storage-access=(), usb=(), window-management=(), xr-spatial-tracking=()';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        StubOidcProvider::start('3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77', 'Alice Example');
        StubIdentityApi::start('cec7633c-828d-5577-8a4a-bbc0cc5aacfe', 'Alice Example');
    }

    /**
     * @return iterable<string, array{string, string, int, bool}>
     */
    public static function answers(): iterable
    {
        yield 'a page' => ['GET', '/login/failed', 200, true];
        yield 'an error page' => ['GET', '/favicon.ico', 404, true];
        yield 'a redirect to the provider' => ['GET', '/', 302, true];
        yield 'no document' => ['GET', '/health/live', 200, false];
        yield 'an answer without a body' => ['POST', '/csp-reports', 400, true];
    }

    #[DataProvider('answers')]
    public function testEveryAnswerHasTheSecurityHeaders(string $method, string $path, int $status, bool $policy): void
    {
        $this->browser->request($method, self::APP . $path);

        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('Strict-Transport-Security', 'max-age=31536000');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
        self::assertResponseHeaderSame('Referrer-Policy', 'same-origin');
        self::assertResponseHeaderSame('Permissions-Policy', self::FEATURES);
        self::assertSame($policy, $this->browser->getResponse()->headers->has('Content-Security-Policy'));
    }

    public function testAPageOfASignedInUserHasThePolicyWithTheNonceOfItsScripts(): void
    {
        self::signIn($this->browser);

        $nonce = $this->nonceOfTheScripts();
        self::assertResponseHeaderSame('Content-Security-Policy', implode('; ', [
            "default-src 'none'",
            sprintf("script-src 'self' 'nonce-%s'", $nonce),
            sprintf("style-src 'self' '%s'", ContentSecurityPolicy::PROGRESS_BAR),
            "img-src 'self'",
            "connect-src 'self'",
            "form-action 'self' https://oidc.test",
            "frame-ancestors 'none'",
            "base-uri 'none'",
            'report-uri /csp-reports',
        ]));
    }

    public function testTwoRequestsOfOneWorkerGetDifferentNonces(): void
    {
        $this->browser->request('GET', self::APP . '/login/failed');
        $first = $this->nonceOfTheScripts();
        $this->browser->request('GET', self::APP . '/login/failed');
        $second = $this->nonceOfTheScripts();

        self::assertNotSame($first, $second);
        self::assertStringContainsString(sprintf("'nonce-%s'", $second), (string) $this->browser->getResponse()->headers->get('Content-Security-Policy'));
    }

    public function testTheLinkOfAnInvitationKeepsItsStricterReferrerPolicy(): void
    {
        $this->browser->request('GET', self::APP . '/invitation?token=' . str_repeat('a', 43));

        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
    }

    public function testTheSessionCookieIsOfThisHostAndOutOfReachOfScripts(): void
    {
        $options = self::getContainer()->getParameter('session.storage.options');
        self::assertIsArray($options);

        self::assertSame('__Host-gm_session', $options['name'] ?? null);
        self::assertTrue($options['cookie_secure'] ?? null);
        self::assertTrue($options['cookie_httponly'] ?? null);
        self::assertSame('lax', $options['cookie_samesite'] ?? null);
        self::assertSame('/', $options['cookie_path'] ?? '/');
        self::assertArrayNotHasKey('cookie_domain', $options);
    }

    /**
     * The nonce of the inline scripts of the page, which is the same for all of them.
     */
    private function nonceOfTheScripts(): string
    {
        self::assertResponseIsSuccessful();
        $scripts = $this->browser->getCrawler()->filter('script');
        self::assertCount(2, $scripts, 'the import map and the script that imports the app');
        $nonce = $scripts->first()->attr('nonce') ?? '';
        self::assertSame($nonce, $scripts->last()->attr('nonce'));
        self::assertMatchesRegularExpression('~^[A-Za-z0-9+/]{24}$~', $nonce);

        return $nonce;
    }
}
