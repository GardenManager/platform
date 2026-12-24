<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Authentication\Infrastructure\Http\LoginController;
use GardenManager\Web\Authentication\Infrastructure\Security\ExpiredLogin;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The login route that the Stimulus controller session-expiry sends a page to: a login at the provider that returns to
 * the page.
 */
#[CoversClass(ExpiredLogin::class)]
#[CoversClass(LoginController::class)]
final class LoginControllerTest extends WebTestCase
{
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';

    private const string EXPIRED = 'Your session expired, so you were signed in again. Changes you had not saved are lost.';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        CapturedLog::clear();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
    }

    public function testTheLoginReturnsToTheTarget(): void
    {
        $this->browser->request('GET', self::APP . '/login?' . http_build_query(['target' => '/_components/turbo?theme=dark']));

        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));

        self::assertResponseRedirects(self::APP . '/_components/turbo?theme=dark');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignTargets(): iterable
    {
        yield 'another host' => ['https://evil.example/'];
        yield 'a network-path reference' => ['//evil.example/'];
        yield 'a backslash after the slash' => ['/\evil.example/'];
        yield 'a backslash later' => ['/a\b'];
        yield 'a relative path' => ['plants'];
        yield 'a control character' => ["/\tevil"];
        yield 'a line feed at the end' => ["/plants\n"];
        yield 'a fragment' => ['/plants#top'];
        yield 'nothing' => [''];
        yield 'two backslashes' => ['\\\\evil.example/'];
        yield 'a line feed between the slashes' => ["/\n/evil.example/"];
        yield 'a space before the slashes' => [' //evil.example/'];
        yield 'a script' => ['javascript:alert(1)'];
    }

    #[DataProvider('foreignTargets')]
    public function testATargetThatIsNoPathOfWebIsIgnored(string $target): void
    {
        $this->browser->request('GET', self::APP . '/?page=2');
        $this->browser->request('GET', self::APP . '/login?' . http_build_query(['target' => $target]));

        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));

        self::assertResponseRedirects(self::APP . '/?page=2', message: 'the target the firewall saved stays');
    }

    /**
     * Targets of a request as a browser sends them, encoded.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function encodedTargets(): iterable
    {
        yield 'an encoded network-path reference' => ['%2F%2Fevil.example%2F', '/'];
        yield 'an encoded backslash' => ['%2F%5Cevil.example%2F', '/'];
        yield 'an encoded tab between the slashes' => ['%2F%09%2Fevil.example%2F', '/'];
        yield 'a slash encoded twice is a path of web' => ['%2F%252Fevil.example%2F', '/%2Fevil.example/'];
        yield 'a page of a tenant with its query' => ['%2Ft%2F' . StubIdentityApi::TENANT_ID . '%2Fmembers%3Fsearch%3Da%2526b%26cursor%3Dx', '/t/' . StubIdentityApi::TENANT_ID . '/members?search=a%26b&cursor=x'];
    }

    #[DataProvider('encodedTargets')]
    public function testAnEncodedTargetIsReadOnceAndStaysOnWeb(string $target, string $page): void
    {
        $this->browser->request('GET', self::APP . '/login?target=' . $target);

        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));

        self::assertResponseRedirects(self::APP . $page);
    }

    public function testALoginAfterAnExpiredSessionTellsTheUserOnThePageItReturnsTo(): void
    {
        $this->browser->request('GET', self::APP . '/login?' . http_build_query(['target' => '/', 'expired' => '1']));
        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));

        self::assertSame([['info', self::EXPIRED]], FlashToasts::typesAndTitles($this->browser->followRedirect()));
        self::assertSame([], FlashToasts::typesAndTitles($this->browser->request('GET', self::APP . '/')), 'the message shows once');
        self::assertNotContains('Translation not found.', CapturedLog::messages());
    }

    public function testAnyOtherLoginTellsNothing(): void
    {
        $this->browser->request('GET', self::APP . '/login?' . http_build_query(['target' => '/']));
        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));

        self::assertSame([], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testAUserWhoSignedInMeanwhileIsToldToo(): void
    {
        self::signIn($this->browser);

        $this->browser->request('GET', self::APP . '/login?' . http_build_query(['target' => '/', 'expired' => '1']));

        self::assertResponseRedirects('/');
        self::assertSame([['info', self::EXPIRED]], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testWithoutATargetTheLoginLandsOnTheLandingPage(): void
    {
        $this->browser->request('GET', self::APP . '/login');

        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));

        self::assertResponseRedirects(self::APP . '/');
    }

    public function testASignedInUserGoesToTheTargetAtOnce(): void
    {
        self::signIn($this->browser);

        $this->browser->request('GET', self::APP . '/login?' . http_build_query(['target' => '/_components/turbo']));
        self::assertResponseRedirects('/_components/turbo');

        $this->browser->request('GET', self::APP . '/login?' . http_build_query(['target' => '//evil.example/']));
        self::assertResponseRedirects('/');
    }
}
