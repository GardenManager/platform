<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Home\Infrastructure\Http\LandingController;
use GardenManager\Web\Tenancy\Infrastructure\Http\OnboardingController;
use GardenManager\Web\Tenancy\Infrastructure\Presentation\TenancyProblemTypes;
use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SelfSignUp;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * The onboarding of a user without a tenant, in a self sign-up cell and in an invite-only one.
 */
#[CoversClass(OnboardingController::class)]
#[CoversClass(LandingController::class)]
#[CoversClass(TenancyProblemTypes::class)]
final class OnboardingControllerTest extends WebTestCase
{
    use SelfSignUp;
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example', 'alice@example.com');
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

    public function testInAnInviteOnlyCellTheOnboardingOnlyExplainsThatAnInvitationIsNeeded(): void
    {
        $page = $this->onboarding(selfSignUp: false);

        self::assertResponseIsSuccessful();
        self::assertSame('Welcome', $page->filter('main h1')->text());
        self::assertSame('This installation is open by invitation only. Ask an administrator of an organization to invite you.', $page->filter('[data-test="invitation-required"]')->text());
        self::assertCount(0, $page->filter('main form'));
        self::assertSame('Choose a tenant', trim($page->filter('[data-test="tenant-switcher-trigger"]')->text()));
        self::assertCount(0, $page->filter('[data-test="tenant-switcher-item"], [data-test="tenant-switcher-create"]'));

        $this->browser->request('POST', self::APP . '/welcome', ['sign_up' => []], server: ['HTTP_ORIGIN' => self::APP]);
        self::assertResponseIsSuccessful();
        self::assertNotContains(['POST', StubIdentityApi::SIGN_UP], self::calls());
    }

    public function testInASelfSignUpCellTheButtonSignsUpAndWaitsForTheNewTenant(): void
    {
        $page = $this->onboarding(selfSignUp: true);
        self::assertSame('Set up your own tenant to start: it keeps your gardens apart from everyone else\'s. You can add organizations and more tenants later.', $page->filter('main header p')->text());
        self::assertSame('New organization', trim($page->filter('[data-test="tenant-switcher-create"]')->text()));

        $this->browser->submit($page->filter('form[data-test="sign-up-form"]')->form());

        $pending = '/tenants/' . StubIdentityApi::SIGNED_UP_TENANT_ID . '/pending';
        self::assertResponseRedirects($pending, Response::HTTP_SEE_OTHER);
        self::assertContains(['POST', StubIdentityApi::SIGN_UP], self::calls());
        self::assertSame('Setting up Alice Example', trim($this->browser->followRedirect()->filter('main h1')->text()));
        StubIdentityApi::settle(StubIdentityApi::SIGNED_UP_TENANT_ID);
        $this->browser->request('GET', self::APP . $pending);
        self::assertResponseRedirects('/t/' . StubIdentityApi::SIGNED_UP_TENANT_ID, Response::HTTP_SEE_OTHER);
        $tenant = $this->browser->followRedirect();
        self::assertSame(StubIdentityApi::SIGNED_UP_TENANT_ID, Valkey::connect()->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
        self::assertSame([StubIdentityApi::enteredTenant(StubIdentityApi::SIGNED_UP_TENANT_ID)], StubIdentityApi::reportedSwitches());
        self::assertSame('Alice Example', $tenant->filter('[data-test="tenant-name"]')->text());
        self::assertSame([['success', 'Your tenant is ready.']], FlashToasts::typesAndTitles($tenant));
    }

    public function testAnEmailThatIsNotVerifiedShowsAtTheButton(): void
    {
        $page = $this->onboarding(selfSignUp: true);
        StubIdentityApi::answer('POST', StubIdentityApi::SIGN_UP, StubIdentityApi::problem(403, ['type' => 'email-not-verified', 'title' => 'Email not verified', 'status' => 403, 'detail' => 'The email of the access token is not verified.']));

        $page = $this->browser->submit($page->filter('form[data-test="sign-up-form"]')->form());

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString(
            'Your email address is not verified. Verify it with your sign-in provider, then try again.',
            $page->filter('form[data-test="sign-up-form"] [data-test="form-errors"]')->text(),
        );
    }

    public function testAUserWithATenantGoesToTheLandingPage(): void
    {
        self::signIn($this->browser);

        $this->browser->request('GET', self::APP . '/welcome');

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
    }

    /**
     * Signs in a user without a tenant, who lands on the onboarding.
     */
    private function onboarding(bool $selfSignUp): Crawler
    {
        self::selfSignUp($selfSignUp);
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        StubIdentityApi::tenants([]);
        $this->browser->request('GET', self::APP . '/welcome');
        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));
        self::assertResponseRedirects(self::APP . '/welcome');

        return $this->browser->followRedirect();
    }

    /**
     * @return list<array{string, string}>
     */
    private static function calls(): array
    {
        return array_map(static fn(array $request): array => [$request['method'], $request['url']], StubIdentityApi::requests());
    }
}
