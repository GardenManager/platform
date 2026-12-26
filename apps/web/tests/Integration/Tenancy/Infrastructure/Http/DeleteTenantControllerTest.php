<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Tenancy\Infrastructure\Form\DeleteTenantType;
use GardenManager\Web\Tenancy\Infrastructure\Http\DeleteTenantController;
use GardenManager\Web\Tenancy\Infrastructure\Http\HttpTenancyApi;
use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubGroupApi;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * The deletion of a tenant, which an admin of its organization confirms with its name.
 */
#[CoversClass(DeleteTenantController::class)]
#[CoversClass(DeleteTenantType::class)]
#[CoversClass(HttpTenancyApi::class)]
final class DeleteTenantControllerTest extends WebTestCase
{
    use SignsIn;

    private const string ALICE = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string SETTINGS = '/t/' . StubIdentityApi::TENANT_ID . '/settings';
    private const string DELETE = '/t/' . StubIdentityApi::TENANT_ID . '/delete';
    private const string DELETION = StubIdentityApi::ORGANIZATIONS . '/' . StubIdentityApi::ORGANIZATION_ID . '/tenants/' . StubIdentityApi::TENANT_ID . '/deletion';
    private const array OF_AN_OWNER = ['can_view_tenant', 'can_view_members', 'can_manage_tenant', 'can_manage_members', 'can_manage_groups', 'can_manage_roles', 'can_view_audit_log'];

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start('3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77', 'Alice Example');
        StubIdentityApi::start(self::ALICE, 'Alice Example');
        StubIdentityApi::tenants([['id' => StubIdentityApi::TENANT_ID, 'name' => 'North plots', 'status' => 'active']]);
        StubGroupApi::joinTenant(self::ALICE, 'Alice Example');
        StubGroupApi::administer(self::ALICE);
        CapturedLog::clear();
        self::signIn($this->browser);
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testAnAdminOfTheOrganizationDeletesTheTenantWithItsName(): void
    {
        $settings = $this->browser->request('GET', self::APP . self::SETTINGS);
        $page = $this->browser->click($settings->filter('[data-test="open-deletion"]')->link());
        self::assertResponseIsSuccessful();
        self::assertSame('Delete North plots?', $page->filter('h1')->text());
        self::assertSame(StubIdentityApi::TENANT_ID, Valkey::connect()->get(LastUsedTenant::PREFIX . self::ALICE));

        $this->submit($page, 'North plots');

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
        $request = StubIdentityApi::lastRequest();
        self::assertSame(['PUT', self::DELETION, '{"name":"North plots"}'], [$request['method'], $request['url'], $request['body']]);
        self::assertFalse(Valkey::connect()->get(LastUsedTenant::PREFIX . self::ALICE), 'The next login does not enter the tenant.');
        $landing = $this->browser->followRedirect();
        self::assertSame([['success', 'North plots is being deleted.']], FlashToasts::typesAndTitles($landing));
        self::assertCount(0, $landing->filter('[data-test="tenant-link"]'), 'A tenant that is being deleted is no link.');
        self::assertStringContainsString('North plots', $landing->filter('main')->text());
    }

    public function testAnotherNameShowsTheErrorAndDeletesNothing(): void
    {
        $page = $this->submit($this->browser->request('GET', self::APP . self::DELETE), 'north plots');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('This is not the name of the tenant.', $page->filter('form[data-test="delete-form"]')->text());
        self::assertSame(['active'], array_column(StubIdentityApi::currentTenants(), 'status'));
    }

    public function testAnOwnerWhoIsNoAdminOfTheOrganizationHasNeitherTheLinkNorThePage(): void
    {
        StubIdentityApi::permissions(self::OF_AN_OWNER);

        $settings = $this->browser->request('GET', self::APP . self::SETTINGS);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $settings->filter('[data-test="deletion-section"]'));

        $this->browser->request('GET', self::APP . self::DELETE);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testARefusalOfIdentityIsThePageOfItsStatus(): void
    {
        $page = $this->browser->request('GET', self::APP . self::DELETE);
        StubIdentityApi::answer('PUT', self::DELETION, StubIdentityApi::problem(403, ['type' => 'permission-denied', 'title' => 'Permission denied', 'status' => 403]));

        $this->submit($page, 'North plots');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAForgedRequestDeletesNothing(): void
    {
        $this->browser->request('POST', self::APP . self::DELETE, [DeleteTenantType::NAME => ['name' => 'North plots', '_token' => 'forged']], server: ['HTTP_ORIGIN' => 'https://elsewhere.test']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertNotContains(self::DELETION, array_column(StubIdentityApi::requests(), 'url'));
    }

    private function submit(Crawler $page, string $name): Crawler
    {
        return $this->browser->submit($page->filter('form[data-test="delete-form"]')->form(), [DeleteTenantType::NAME . '[name]' => $name]);
    }
}
