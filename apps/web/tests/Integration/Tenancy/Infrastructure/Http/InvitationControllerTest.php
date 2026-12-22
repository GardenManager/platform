<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use GardenManager\Web\Tenancy\Application\View\InvitationState;
use GardenManager\Web\Tenancy\Application\View\PresentedInvitation;
use GardenManager\Web\Tenancy\Infrastructure\Http\HttpInvitationApi;
use GardenManager\Web\Tenancy\Infrastructure\Http\InvitationController;
use GardenManager\Web\Tenancy\Infrastructure\Http\InvitationCookie;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SelfSignUp;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The link of an invitation, opened with and without a login.
 */
#[CoversClass(InvitationController::class)]
#[CoversClass(InvitationCookie::class)]
#[CoversClass(HttpInvitationApi::class)]
#[CoversClass(InvitationState::class)]
#[CoversClass(PresentedInvitation::class)]
final class InvitationControllerTest extends WebTestCase
{
    use SelfSignUp;
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string TOKEN = 'q0Yw3v8Zk1nB5tR7uX9pL2mC4dF6gH8jK0sA1eI3oU5';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example', 'alice@example.com');
        StubIdentityApi::invitation(self::TOKEN);
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        self::selfSignUp(false);
        parent::tearDown();
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testAVisitorSignsInSeesTheInvitationAndJoinsTheTenantAndTheTokenStaysInTheCookie(): void
    {
        self::selfSignUp(true);
        self::ensureKernelShutdown();
        $spans = RecordedSpans::start();
        try {
            $this->browser = self::createClient();
            StubIdentityApi::tenants([]);

            $this->openLink();
            self::assertResponseRedirects('/invitation', 303);
            self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
            self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
            self::assertCount(1, $this->browser->getResponse()->headers->getCookies(), 'The link starts no session.');

            $page = $this->browser->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertSame('You have an invitation', $page->filter('main h1')->text());
            self::assertStringNotContainsString(StubIdentityApi::INVITING_TENANT_NAME, $page->html());
            self::assertSame([], StubIdentityApi::requests(), 'identity is asked only for a signed-in user.');

            $signIn = $page->filter('[data-test="sign-in"]');
            self::assertSame('false', $signIn->attr('data-turbo'));
            $this->browser->click($signIn->link());
            $authorization = self::authorizationRequest($this->browser->getResponse());
            self::returnFromProvider($this->browser, $authorization);
            self::assertResponseRedirects('/invitation');
            $page = $this->browser->followRedirect();

            self::assertResponseIsSuccessful();
            self::assertSame('Join South plots', $page->filter('[data-test="invitation-title"]')->text());
            self::assertSame('Sam Example invited you to become a member.', $page->filter('[data-test="invitation-message"]')->text());
            self::assertSame('You are signed in as Alice Example. This account becomes the member.', $page->filter('[data-test="invitation-account"]')->text());
            self::assertNotContains(['POST', StubIdentityApi::ACCEPT_INVITATION], self::calls(), 'Only the button accepts.');
            self::assertNotContains(['POST', StubIdentityApi::SIGN_UP], self::calls(), 'A login that returns to the invitation signs nobody up.');
            $html = $page->html();
            $session = $this->session();

            $this->accept($page);
            self::assertResponseRedirects('/t/' . StubIdentityApi::INVITING_TENANT_ID, 303);
            self::assertNull($this->browser->getCookieJar()->get(InvitationCookie::NAME, '/invitation', 'app.gm.localtest.me'));
            $tenant = $this->browser->followRedirect();
            self::assertSame('South plots', $tenant->filter('[data-test="tenant-name"]')->text());
            self::assertSame([['success', 'You are a member now.']], FlashToasts::typesAndTitles($tenant));

            $places = ['the page' => $html, 'the session' => $session . $this->session(), 'the request of the provider' => json_encode($authorization, JSON_THROW_ON_ERROR), 'the log' => CapturedLog::output(), 'the spans' => $spans->dump(), 'the URLs of identity' => json_encode(self::calls(), JSON_THROW_ON_ERROR)];
            self::assertStringContainsString('WebUser', $places['the session']);
            self::assertStringContainsString('/invitation', $places['the log']);
            self::assertStringContainsString('/invitation', $places['the spans']);
            foreach ($places as $place => $content) {
                self::assertStringNotContainsString(self::TOKEN, $content, $place);
            }
        } finally {
            $spans->stop();
        }
    }

    public function testASignedInUserSeesTheInvitationAtOnceAndAnInviterWithoutANameIsLeftOut(): void
    {
        StubIdentityApi::invitation(self::TOKEN, null);
        self::signIn($this->browser);

        $page = $this->invitation();

        self::assertResponseIsSuccessful();
        self::assertSame('You were invited to become a member.', $page->filter('[data-test="invitation-message"]')->text());
        $this->accept($page);
        self::assertResponseRedirects('/t/' . StubIdentityApi::INVITING_TENANT_ID, 303);
    }

    public function testAUsedLinkSaysSoAlsoWhenSomeoneElseWasFaster(): void
    {
        self::signIn($this->browser);
        $page = $this->invitation();
        StubIdentityApi::tenants([...StubIdentityApi::currentTenants(), ['id' => StubIdentityApi::INVITING_TENANT_ID, 'name' => 'South plots', 'status' => 'active']]);

        $this->accept($page);
        self::assertResponseRedirects('/invitation', 303);
        $page = $this->browser->followRedirect();

        self::assertResponseStatusCodeSame(410);
        self::assertSame('This invitation was already used', $page->filter('[data-test="invitation-title"]')->text());
        self::assertCount(0, $page->filter('[data-test="invitation-form"]'));
        self::assertSame('/', $page->filter('[data-test="invitation-home"]')->attr('href'));
    }

    #[TestWith(['invitation-expired', 410, 410, 'This invitation expired'])]
    #[TestWith(['invitation-revoked', 410, 410, 'This invitation was withdrawn'])]
    #[TestWith(['invitation-already-accepted', 410, 410, 'This invitation was already used'])]
    #[TestWith(['invitation-not-found', 404, 404, 'This link does not work'])]
    #[TestWith(['tenant-suspended', 403, 409, 'You cannot join this tenant'])]
    #[TestWith(['tenant-deleting', 410, 409, 'You cannot join this tenant'])]
    public function testEachRefusalOfTheTokenHasItsOwnPage(string $type, int $answered, int $status, string $title): void
    {
        self::signIn($this->browser);
        StubIdentityApi::answer('POST', StubIdentityApi::PREVIEW_INVITATION, StubIdentityApi::problem($answered, ['type' => $type, 'title' => 'Refused', 'status' => $answered]));

        $page = $this->invitation();

        self::assertResponseStatusCodeSame($status);
        self::assertSame($title, $page->filter('[data-test="invitation-title"]')->text());
        self::assertSame($title, $page->filter('title')->text());
        self::assertCount(0, $page->filter('[data-test="invitation-form"]'));
    }

    public function testAMemberGetsALinkIntoTheTenantAndNoButton(): void
    {
        self::signIn($this->browser);
        StubIdentityApi::answer('POST', StubIdentityApi::PREVIEW_INVITATION, new MockResponse(json_encode([
            'tenantId' => StubIdentityApi::TENANT_ID, 'tenantName' => 'North plots', 'inviterName' => 'Sam Example', 'expiresAt' => '2026-12-29T10:00:00+00:00', 'member' => true,
        ], JSON_THROW_ON_ERROR), ['response_headers' => ['Content-Type' => 'application/json']]));

        $page = $this->invitation();

        self::assertResponseIsSuccessful();
        self::assertSame('You already belong to North plots', $page->filter('[data-test="invitation-title"]')->text());
        self::assertSame('/t/' . StubIdentityApi::TENANT_ID, $page->filter('[data-test="invitation-tenant"]')->attr('href'));
        self::assertCount(0, $page->filter('[data-test="invitation-form"]'));
    }

    public function testAnyOtherFailureOfIdentityIsAnErrorPage(): void
    {
        self::signIn($this->browser);
        StubIdentityApi::answer('POST', StubIdentityApi::PREVIEW_INVITATION, StubIdentityApi::problem(503, ['type' => 'service-unavailable', 'title' => 'Service Unavailable', 'status' => 503]));

        $page = $this->invitation();

        self::assertResponseStatusCodeSame(502);
        self::assertSame('502', $page->filter('[data-test="error-page"]')->attr('data-status'));
    }

    #[TestWith(['?token='])]
    #[TestWith(['?token[]=' . self::TOKEN])]
    #[TestWith(['?token=not%20a%20token'])]
    public function testALinkWithoutATokenForgetsTheOneBeforeAndDoesNotWork(string $query): void
    {
        $this->openLink();

        $this->browser->request('GET', self::APP . '/invitation' . $query);
        self::assertResponseRedirects('/invitation', 303);
        $page = $this->browser->followRedirect();

        self::assertResponseStatusCodeSame(404);
        self::assertSame('This link does not work', $page->filter('[data-test="invitation-title"]')->text());
        self::signIn($this->browser);
        $this->browser->request('GET', self::APP . '/invitation');
        self::assertResponseStatusCodeSame(404);
        self::assertNotContains(['POST', StubIdentityApi::PREVIEW_INVITATION], self::calls());
    }

    public function testAFormWithoutALoginLeadsToTheSignInAndAcceptsNothing(): void
    {
        $this->openLink();

        $this->browser->request('POST', self::APP . '/invitation', ['accept_invitation' => []], server: ['HTTP_ORIGIN' => self::APP]);

        self::assertResponseRedirects('/invitation', 303);
        self::assertSame([], StubIdentityApi::requests());
    }

    public function testAFormOfAnotherSiteAcceptsNothing(): void
    {
        self::signIn($this->browser);
        $form = $this->invitation()->filter('form[data-test="invitation-form"]')->form();

        $this->browser->submit($form, serverParameters: ['HTTP_ORIGIN' => 'https://elsewhere.example', 'HTTP_REFERER' => 'https://elsewhere.example/', 'HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertResponseStatusCodeSame(422);
        self::assertNotContains(['POST', StubIdentityApi::ACCEPT_INVITATION], self::calls());
    }

    public function testAPageAcceptsOnlyTheInvitationItShowsAfterAnotherTabOpenedAnotherLink(): void
    {
        self::signIn($this->browser);
        $first = $this->invitation();
        $other = strrev(self::TOKEN);
        StubIdentityApi::invitation($other);
        $this->browser->request('GET', self::APP . '/invitation?token=' . $other);
        $second = $this->browser->followRedirect();

        $this->accept($first);
        self::assertResponseRedirects('/invitation', 303);
        self::assertSame([['info', 'You opened another invitation meanwhile. This page shows that one now.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
        $fields = $first->filter('form[data-test="invitation-form"]')->form()->getPhpValues();
        self::assertIsArray($fields['accept_invitation'] ?? null);
        self::assertArrayHasKey('invitation', $fields['accept_invitation']);
        unset($fields['accept_invitation']['invitation']);
        $this->browser->request('POST', self::APP . '/invitation', $fields, server: ['HTTP_ORIGIN' => self::APP]);
        self::assertResponseRedirects('/invitation', 303, 'A form that names no invitation accepts none.');
        self::assertNotContains(['POST', StubIdentityApi::ACCEPT_INVITATION], self::calls());

        $this->accept($second);
        self::assertResponseRedirects('/t/' . StubIdentityApi::INVITING_TENANT_ID, 303);
        self::assertSame(json_encode(['token' => $other], JSON_THROW_ON_ERROR), array_find(StubIdentityApi::requests(), static fn(array $request): bool => StubIdentityApi::ACCEPT_INVITATION === $request['url'])['body'] ?? null);
    }

    public function testAnAccessTokenRefusedAtTheButtonMakesThePageSignInAndKeepsTheInvitation(): void
    {
        self::signIn($this->browser);
        $page = $this->invitation();
        StubIdentityApi::answer('POST', StubIdentityApi::ACCEPT_INVITATION, StubIdentityApi::problem(401, ['type' => 'unauthenticated', 'title' => 'Unauthenticated', 'status' => 401]));

        $turbo = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml'];
        $this->browser->submit($page->filter('form[data-test="invitation-form"]')->form(), serverParameters: ['HTTP_ORIGIN' => self::APP] + $turbo);
        self::assertResponseRedirects('/');
        $this->browser->request('GET', self::APP . '/', server: $turbo);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Login-Required', '1');
        $page = $this->invitationPage();
        self::assertCount(1, $page->filter('[data-test="invitation-sign-in"]'), 'The page that session-expiry signs in for still has its invitation.');
    }

    public function testARefusedAccessTokenStartsANewLoginThatKeepsTheInvitationAndTheSessionNoToken(): void
    {
        self::signIn($this->browser);
        StubIdentityApi::answer('POST', StubIdentityApi::PREVIEW_INVITATION, StubIdentityApi::problem(401, ['type' => 'unauthenticated', 'title' => 'Unauthenticated', 'status' => 401]));

        $this->openLink();
        $this->browser->followRedirect();
        self::assertResponseRedirects(self::APP . '/invitation');
        self::assertStringNotContainsString(self::TOKEN, $this->session());
        $page = $this->browser->followRedirect();

        self::assertCount(1, $page->filter('[data-test="invitation-sign-in"]'));
    }

    private function openLink(): void
    {
        $this->browser->request('GET', self::APP . '/invitation?token=' . self::TOKEN);
    }

    private function invitation(): Crawler
    {
        $this->openLink();

        return $this->browser->followRedirect();
    }

    private function invitationPage(): Crawler
    {
        return $this->browser->request('GET', self::APP . '/invitation');
    }

    private function accept(Crawler $page): void
    {
        $this->browser->submit($page->filter('form[data-test="invitation-form"]')->form(), serverParameters: ['HTTP_ORIGIN' => self::APP]);
    }

    /**
     * What the session of the last request holds.
     */
    private function session(): string
    {
        return serialize($this->browser->getRequest()->getSession()->all());
    }

    /**
     * @return list<array{string, string}>
     */
    private static function calls(): array
    {
        return array_map(static fn(array $request): array => [$request['method'], $request['url']], StubIdentityApi::requests());
    }
}
