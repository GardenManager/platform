<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Tenancy\Infrastructure\Security;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Authentication\Infrastructure\Security\SessionLoginReturn;
use GardenManager\Web\Tenancy\Infrastructure\Http\UserTenants;
use GardenManager\Web\Tenancy\Infrastructure\Security\EnterTenantOnLogin;
use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use GardenManager\Web\Tests\Fixture\SelfSignUp;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use Redis;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Where a login lands: the tenant it signs up in, the last-used tenant while it is still the user's, or the landing
 * page.
 */
#[CoversClass(EnterTenantOnLogin::class)]
#[CoversClass(SessionLoginReturn::class)]
#[CoversClass(LastUsedTenant::class)]
#[CoversClass(UserTenants::class)]
final class EnterTenantOnLoginTest extends WebTestCase
{
    use SelfSignUp;
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string OTHER_TENANT = '01JF3Q7X8Y9Z0A1B2C3D4E5FAM';

    private KernelBrowser $browser;
    private Redis $redis;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->redis = Valkey::connect();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example', 'alice@example.com');
        CapturedLog::clear();
    }

    protected function tearDown(): void
    {
        self::selfSignUp(false);
        parent::tearDown();
    }

    public function testWithoutALastUsedTenantTheLoginLandsOnTheLandingPage(): void
    {
        $this->startBrowser();

        self::assertResponseRedirects(self::APP . '/');
        self::assertSame([['POST', StubIdentityApi::SESSION]], self::calls());
    }

    public function testTheLoginEntersTheLastUsedTenantWhileItIsOneOfTheUsersActiveTenants(): void
    {
        StubIdentityApi::tenants([
            ['id' => StubIdentityApi::TENANT_ID, 'name' => 'North plots', 'status' => 'active'],
            ['id' => StubIdentityApi::CREATED_TENANT_ID, 'name' => 'South plots', 'status' => 'active'],
            ['id' => self::OTHER_TENANT, 'name' => 'East plots', 'status' => 'active'],
        ]);
        $this->lastUsed(self::OTHER_TENANT);

        $this->startBrowser();

        self::assertResponseRedirects('/t/' . self::OTHER_TENANT);
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-test="tenant-name"]', 'East plots');
        self::assertSame([], StubIdentityApi::reportedSwitches(), 'the user stays in the tenant they used last');
    }

    public function testTheLoginEntersTheLastUsedTenantThatTheUserOnlyAdministers(): void
    {
        StubIdentityApi::tenants([
            ['id' => StubIdentityApi::TENANT_ID, 'name' => 'North plots', 'status' => 'active'],
            ['id' => self::OTHER_TENANT, 'name' => 'East plots', 'status' => 'active', 'access' => 'organization-admin'],
        ]);
        $this->lastUsed(self::OTHER_TENANT);

        $this->startBrowser();

        self::assertResponseRedirects('/t/' . self::OTHER_TENANT);
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-test="tenant-name"]', 'East plots');
    }

    public function testALastUsedTenantThatIsNoLongerTheUsersLandsOnTheLandingPageAndIsForgotten(): void
    {
        $this->lastUsed(self::OTHER_TENANT);

        $this->startBrowser();

        self::assertResponseRedirects(self::APP . '/');
        self::assertFalse($this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-test="tenant-link"]', StubIdentityApi::TENANT_NAME);
    }

    public function testALastUsedTenantThatIsNotActiveLandsOnTheLandingPage(): void
    {
        StubIdentityApi::tenants([['id' => StubIdentityApi::TENANT_ID, 'name' => 'North plots', 'status' => 'suspended']]);
        $this->lastUsed(StubIdentityApi::TENANT_ID);

        $this->startBrowser();

        self::assertResponseRedirects(self::APP . '/');
        self::assertFalse($this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
    }

    public function testALoginAskedToReturnToTheLandingPageStaysThere(): void
    {
        $this->lastUsed(StubIdentityApi::TENANT_ID);

        $this->browser->request('GET', self::APP . '/login?target=' . rawurlencode('/'));
        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));

        self::assertResponseRedirects(self::APP . '/');
        self::assertSame(StubIdentityApi::TENANT_ID, $this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID), 'it stays the last-used tenant');
    }

    public function testALoginRestartedOnTheLandingPageReturnsToIt(): void
    {
        $this->startBrowser();
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        $this->lastUsed(StubIdentityApi::TENANT_ID);
        StubIdentityApi::answer('GET', StubIdentityApi::MY_TENANTS, StubIdentityApi::problem(401, ['type' => 'unauthenticated', 'title' => 'Unauthenticated', 'status' => 401], ['WWW-Authenticate' => 'Bearer']));

        $this->browser->request('GET', self::APP . '/');
        self::assertResponseRedirects(self::APP . '/');
        $this->browser->followRedirect();
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example', 'alice@example.com');
        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));

        self::assertResponseRedirects(self::APP . '/', message: 'identity lists the last-used tenant again, which a login without the mark would enter');
        self::assertSame([['POST', StubIdentityApi::SESSION]], self::calls());
    }

    public function testALoginWithoutATargetEntersTheLastUsedTenant(): void
    {
        $this->lastUsed(StubIdentityApi::TENANT_ID);

        $this->browser->request('GET', self::APP . '/login');
        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));

        self::assertResponseRedirects('/t/' . StubIdentityApi::TENANT_ID);
    }

    public function testALoginThatStartedOnAnotherPageReturnsThere(): void
    {
        $this->lastUsed(StubIdentityApi::TENANT_ID);

        $this->browser->request('GET', self::APP . '/login?target=' . rawurlencode('/organizations/new'));
        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));

        self::assertResponseRedirects(self::APP . '/organizations/new');
    }

    public function testInASelfSignUpCellAUserWithoutATenantSignsUpAndEntersTheNewTenant(): void
    {
        self::selfSignUp(true);
        StubIdentityApi::tenants([]);

        $this->startBrowser();

        self::assertResponseRedirects('/t/' . StubIdentityApi::SIGNED_UP_TENANT_ID);
        self::assertSame(
            [['POST', StubIdentityApi::SESSION], ['GET', StubIdentityApi::MY_TENANTS], ['POST', StubIdentityApi::SIGN_UP], ['GET', StubIdentityApi::MY_TENANTS]],
            self::calls(),
        );
        $this->browser->followRedirect();
        self::assertSame(StubIdentityApi::SIGNED_UP_TENANT_ID, $this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
        self::assertSame([StubIdentityApi::enteredTenant(StubIdentityApi::SIGNED_UP_TENANT_ID)], StubIdentityApi::reportedSwitches());
        self::assertSelectorTextSame('[data-test="tenant-name"]', 'Alice Example');
    }

    public function testInASelfSignUpCellAUserWithATenantDoesNotSignUp(): void
    {
        self::selfSignUp(true);

        $this->startBrowser();

        self::assertResponseRedirects(self::APP . '/');
        self::assertNotContains(['POST', StubIdentityApi::SIGN_UP], self::calls());
    }

    public function testInASelfSignUpCellAUserWhoOnlyAdministersTenantsDoesNotSignUp(): void
    {
        self::selfSignUp(true);
        StubIdentityApi::tenants([['id' => self::OTHER_TENANT, 'name' => 'East plots', 'status' => 'active', 'access' => 'organization-admin']]);

        $this->startBrowser();

        self::assertResponseRedirects(self::APP . '/');
        self::assertNotContains(['POST', StubIdentityApi::SIGN_UP], self::calls());
    }

    public function testInAnInviteOnlyCellAUserWithoutATenantDoesNotSignUpAndIsShownTheOnboarding(): void
    {
        StubIdentityApi::tenants([]);

        $this->startBrowser();

        self::assertResponseRedirects(self::APP . '/');
        self::assertNotContains(['POST', StubIdentityApi::SIGN_UP], self::calls());
        $this->browser->followRedirect();
        self::assertResponseRedirects('/welcome');
    }

    public function testARefusedSignUpKeepsTheLoginOnTheLandingPage(): void
    {
        self::selfSignUp(true);
        StubIdentityApi::tenants([]);
        StubIdentityApi::answer('POST', StubIdentityApi::SIGN_UP, StubIdentityApi::problem(403, ['type' => 'email-not-verified', 'title' => 'Email not verified', 'status' => 403]));

        $this->startBrowser();

        self::assertResponseRedirects(self::APP . '/');
        $this->browser->followRedirect();
        self::assertResponseRedirects('/welcome');
        self::assertNotSame([], array_filter(CapturedLog::messages('notice'), static fn(string $message): bool => str_starts_with($message, 'The login stays on the landing page: ') && str_contains($message, 'v1/me/sign-up')));
    }

    public function testAFailureOfIdentityKeepsTheLoginOnTheLandingPage(): void
    {
        $this->lastUsed(StubIdentityApi::TENANT_ID);
        StubIdentityApi::answer('GET', StubIdentityApi::MY_TENANTS, StubIdentityApi::problem(503, ['type' => 'service-unavailable', 'title' => 'Service Unavailable', 'status' => 503]));

        $this->startBrowser();

        self::assertResponseRedirects(self::APP . '/');
        $tokens = self::getContainer()->get('security.token_storage');
        self::assertInstanceOf(TokenStorageInterface::class, $tokens);
        self::assertNotNull($tokens->getToken());
    }

    /**
     * Starts the login at the landing page and answers it at the stub.
     */
    private function startBrowser(): void
    {
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $this->browser->request('GET', self::APP . '/');
        self::returnFromProvider($this->browser, self::authorizationRequest($this->browser->getResponse()));
    }

    private function lastUsed(string $tenantId): void
    {
        $this->redis->setex(LastUsedTenant::PREFIX . self::PRINCIPAL_ID, 600, $tenantId);
    }

    /**
     * @return list<array{string, string}>
     */
    private static function calls(): array
    {
        return array_map(static fn(array $request): array => [$request['method'], $request['url']], StubIdentityApi::requests());
    }
}
