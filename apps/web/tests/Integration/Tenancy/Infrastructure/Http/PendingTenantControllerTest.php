<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Tenancy\Infrastructure\Http\PendingTenantController;
use GardenManager\Web\Tenancy\Infrastructure\Http\PendingTenants;
use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use GardenManager\Web\Tenancy\Infrastructure\Twig\PendingTenant;
use GardenManager\Web\Tenancy\Infrastructure\Twig\TenantSwitcher;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page that waits for a new tenant and the Live Component on it, as the browser polls it.
 */
#[CoversClass(PendingTenantController::class)]
#[CoversClass(PendingTenants::class)]
#[CoversClass(PendingTenant::class)]
#[CoversClass(TenantSwitcher::class)]
final class PendingTenantControllerTest extends WebTestCase
{
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string PENDING = StubIdentityApi::CREATED_TENANT_ID;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
        StubIdentityApi::tenants([
            ['id' => StubIdentityApi::TENANT_ID, 'name' => 'North plots', 'status' => 'active'],
            ['id' => self::PENDING, 'name' => 'South plots', 'status' => 'provisioning', 'access' => 'organization-admin'],
        ]);
        CapturedLog::clear();
        self::signIn($this->browser);
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testThePageLooksAgainWhileTheTenantIsBeingSetUp(): void
    {
        $page = $this->pending();

        self::assertResponseIsSuccessful();
        self::assertSame(['Setting up South plots', 'delay(2000)|check'], [trim($page->filter('main h1')->text()), $page->filter('[data-test="pending-tenant"]')->attr('data-poll')]);
        self::assertCount(1, $page->filter('[data-test="pending-tenant"] [role="status"]'));

        $component = $this->poll($page);

        self::assertResponseIsSuccessful();
        self::assertSame('delay(2000)|check', $component->filter('[data-test="pending-tenant"]')->attr('data-poll'));
    }

    public function testThePageEntersTheTenantOnceItIsActive(): void
    {
        $page = $this->pending();
        StubIdentityApi::settle(self::PENDING);

        $this->poll($page);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertResponseHeaderSame('X-Live-Redirect', '1');
        self::assertResponseHeaderSame('Location', '/t/' . self::PENDING);
        $tenant = $this->browser->request('GET', self::APP . '/t/' . self::PENDING);
        self::assertSame('South plots', $tenant->filter('[data-test="tenant-name"]')->text());
        self::assertSame([['success', 'Your tenant is ready.']], FlashToasts::typesAndTitles($tenant));
        self::assertSame(self::PENDING, Valkey::connect()->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
    }

    public function testThePageSaysThatTheTenantCouldNotBeSetUpAndLooksNoMore(): void
    {
        $page = $this->pending();
        StubIdentityApi::settle(self::PENDING, 'failed');

        $component = $this->poll($page);

        self::assertResponseIsSuccessful();
        self::assertSame('South plots could not be set up', trim($component->filter('h1')->text()));
        self::assertNull($component->filter('[data-test="pending-tenant"]')->attr('data-poll'));
        $page = $this->pending();
        self::assertSame('South plots could not be set up', trim($page->filter('main h1')->text()));
        self::assertStringContainsString('South plots could not be set up', $page->filter('title')->text());
        self::assertNull($page->filter('[data-test="pending-tenant"]')->attr('data-poll'));
    }

    public function testAnIdentityThatDoesNotAnswerIsAskedAgainWithoutAMessage(): void
    {
        $page = $this->pending();
        StubIdentityApi::answer('GET', StubIdentityApi::MY_TENANTS, StubIdentityApi::problem(503, ['type' => 'service-unavailable', 'title' => 'Service Unavailable', 'status' => 503]));

        $component = $this->poll($page);

        self::assertResponseIsSuccessful();
        self::assertSame('delay(2000)|check', $component->filter('[data-test="pending-tenant"]')->attr('data-poll'));
    }

    #[TestWith([StubIdentityApi::SIGNED_UP_TENANT_ID], 'a tenant of others')]
    #[TestWith([self::PENDING, 'suspended'], 'a suspended tenant')]
    public function testAnyOtherTenantLeadsToTheLandingPage(string $tenant, ?string $status = null): void
    {
        if (null !== $status) {
            StubIdentityApi::settle($tenant, $status);
        }

        $this->browser->request('GET', sprintf('%s/tenants/%s/pending', self::APP, $tenant));

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
        self::assertSame([['warning', 'That tenant is not available to you. Choose one of yours.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    #[TestWith(['provisioning', 'Being set up'])]
    #[TestWith(['failed', 'Setup failed'])]
    #[TestWith(['suspended', 'Not available'])]
    public function testTheSwitcherMarksATenantThatCannotBeEnteredAndItsPagesLeadToTheLandingPage(string $status, string $mark): void
    {
        StubIdentityApi::settle(self::PENDING, $status);

        $page = $this->browser->request('GET', self::APP . '/');

        $marked = $page->filter('[data-test="tenant-switcher-unavailable"]');
        self::assertCount(1, $marked);
        self::assertSame(['div', 'true', null, $status], [$marked->nodeName(), $marked->attr('aria-disabled'), $marked->attr('href'), $marked->attr('data-status')]);
        self::assertSame('South plots ' . $mark, $marked->text());
        self::assertSame(['North plots'], $page->filter('[data-test="tenant-switcher-item"]')->each(static fn(Crawler $item): string => trim($item->text())));

        $this->browser->request('GET', self::APP . '/t/' . self::PENDING);

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
    }

    private function pending(): Crawler
    {
        return $this->browser->request('GET', sprintf('%s/tenants/%s/pending', self::APP, self::PENDING));
    }

    /**
     * Calls the action that the page polls, with the props the page holds.
     */
    private function poll(Crawler $page): Crawler
    {
        $component = $page->filter('[data-test="pending-tenant"]');

        return $this->browser->request(
            'POST',
            self::APP . $component->attr('data-live-url-value') . '/check',
            ['data' => json_encode(['props' => json_decode((string) $component->attr('data-live-props-value'), true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR)],
            server: ['HTTP_ACCEPT' => 'application/vnd.live-component+html', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ORIGIN' => self::APP],
        );
    }
}
