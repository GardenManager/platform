<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\Security;

use GardenManager\Web\Authentication\Infrastructure\Security\KeepSessionCookie;
use GardenManager\Web\Authentication\Infrastructure\Security\LoginEntryPoint;
use GardenManager\Web\Shell\Application\Query\TurboRequest;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request without a login: one that Turbo or a Live Component fetches gets the 401 with the marker, any other request
 * the redirect to the provider.
 */
#[CoversClass(KeepSessionCookie::class)]
#[CoversClass(LoginEntryPoint::class)]
#[CoversClass(TurboRequest::class)]
final class LoginEntryPointTest extends WebTestCase
{
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string TARGET_PATH = '_security.' . LoginEntryPoint::FIREWALL . '.target_path';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>}>
     */
    public static function fetchedRequests(): iterable
    {
        yield 'a visit of Turbo Drive' => ['GET', '/?page=2', ['HTTP_ACCEPT' => 'text/html, application/xhtml+xml', 'HTTP_X_TURBO_REQUEST_ID' => '0f7c1f4e-3f63-4d6a-9d0b-2f1a6f0f9d4e']];
        yield 'the prefetch of a link' => ['GET', '/?page=2', ['HTTP_X_TURBO_REQUEST_ID' => '0f7c1f4e-3f63-4d6a-9d0b-2f1a6f0f9d4e', 'HTTP_X_SEC_PURPOSE' => 'prefetch']];
        yield 'a Turbo Frame' => ['GET', '/', ['HTTP_TURBO_FRAME' => 'garden-plant']];
        yield 'a link of a Turbo Frame to a path that does not exist' => ['GET', '/plants/01JFX2', ['HTTP_TURBO_FRAME' => 'garden-plant']];
        yield 'a form that Turbo submits' => ['POST', '/plants', ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml']];
        yield 'a form that Turbo submits in a Turbo Frame' => ['POST', '/plants', ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml', 'HTTP_TURBO_FRAME' => 'garden-plant']];
        yield 'a re-render of a Live Component' => ['GET', '/_live/DesignSystem:DataTable', ['HTTP_ACCEPT' => 'application/vnd.live-component+html', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']];
        yield 'an action of a Live Component' => ['POST', '/_live/DesignSystem:DataTable/sort', ['HTTP_ACCEPT' => 'application/vnd.live-component+html', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('fetchedRequests')]
    public function testAFetchedRequestIsA401WithTheMarkerAndNoRedirect(string $method, string $path, array $headers): void
    {
        $this->browser->request($method, self::APP . $path, server: $headers);

        $response = $this->browser->getResponse();
        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame('1', $response->headers->get(LoginEntryPoint::MARKER));
        self::assertFalse($response->headers->has('Location'));
        self::assertSame('', (string) $response->getContent());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertNull($this->savedTargetPath(), 'the firewall keeps no URL of a fetched request to return to');
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('fetchedRequests')]
    public function testAFetchedRequestDuringALoginKeepsThePageThatTheLoginReturnsTo(string $method, string $path, array $headers): void
    {
        $page = '/t/' . StubIdentityApi::TENANT_ID . '/members?search=Robin';
        $this->browser->request('GET', self::APP . '/login?' . http_build_query(['target' => $page, 'expired' => '1']));
        $login = self::authorizationRequest($this->browser->getResponse());

        $this->browser->request($method, self::APP . $path, server: $headers);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        self::returnFromProvider($this->browser, $login);
        self::assertResponseRedirects(self::APP . $page);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function pageRequests(): iterable
    {
        yield 'a page' => [[]];
        yield 'a page of a browser' => [['HTTP_ACCEPT' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'HTTP_SEC_FETCH_MODE' => 'navigate']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('pageRequests')]
    public function testAPageStillRedirectsToTheProviderAndReturnsToItself(array $headers): void
    {
        $this->browser->request('GET', self::APP . '/?page=2', server: $headers);

        self::authorizationRequest($this->browser->getResponse());
        self::assertFalse($this->browser->getResponse()->headers->has(LoginEntryPoint::MARKER));
        self::assertSame(self::APP . '/?page=2', $this->savedTargetPath());
    }

    public function testASignedInUserGetsThePartOfThePage(): void
    {
        self::signIn($this->browser);

        $this->browser->request('GET', self::APP . '/', server: ['HTTP_TURBO_FRAME' => 'home-landing']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-test="signed-in-as"]', 'Signed in as Alice Example');
    }

    public function testTheMarkerLeavesAnUnknownSessionCookieToTheLogin(): void
    {
        $this->browser->getCookieJar()->set(new Cookie('MOCKSESSID', 'aaaaaaaaaaaaaaaaaaaaaaaaaa', path: '/', domain: 'app.gm.localtest.me', secure: true));

        $this->browser->request('GET', self::APP . '/', server: ['HTTP_TURBO_FRAME' => 'home-landing']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertSame([], $this->browser->getResponse()->headers->getCookies());
    }

    public function testATokenRefusedInAFrameIsTheMarkerAtOnce(): void
    {
        self::signIn($this->browser);
        StubIdentityApi::answer('GET', StubIdentityApi::ME, StubIdentityApi::problem(401, ['type' => 'unauthenticated', 'title' => 'Unauthenticated', 'status' => 401]));

        $this->browser->request('GET', self::APP . '/?page=2', server: ['HTTP_TURBO_FRAME' => 'home-landing']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertResponseHeaderSame(LoginEntryPoint::MARKER, '1');
    }

    private function savedTargetPath(): ?string
    {
        $session = $this->browser->getRequest()->getSession();
        $target = $session->isStarted() || '' !== $session->getId() ? $session->get(self::TARGET_PATH) : null;

        return is_string($target) ? $target : null;
    }
}
