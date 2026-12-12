<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\Http;

use GardenManager\Web\Authentication\Infrastructure\Http\LoginController;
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
#[CoversClass(LoginController::class)]
final class LoginControllerTest extends WebTestCase
{
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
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
    }

    #[DataProvider('foreignTargets')]
    public function testATargetThatIsNoPathOfWebIsIgnored(string $target): void
    {
        $this->browser->request('GET', self::APP . '/?page=2');
        $this->browser->request('GET', self::APP . '/login?' . http_build_query(['target' => $target]));

        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));

        self::assertResponseRedirects(self::APP . '/?page=2', message: 'the target the firewall saved stays');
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
