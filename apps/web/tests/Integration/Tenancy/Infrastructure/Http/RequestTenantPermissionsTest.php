<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\AuditLog\Infrastructure\Navigation\AuditLogNavigation;
use GardenManager\Web\Tenancy\Infrastructure\Http\HttpTenancyApi;
use GardenManager\Web\Tenancy\Infrastructure\Http\RequestTenantPermissions;
use GardenManager\Web\Tenancy\Infrastructure\Navigation\TenancyNavigation;
use GardenManager\Web\Tenancy\Infrastructure\Twig\Permissions;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The permissions of the user in the tenant of a page, which identity answers once per request, hide the entries of
 * the sidebar and the actions that the user may not use.
 */
#[CoversClass(RequestTenantPermissions::class)]
#[CoversClass(HttpTenancyApi::class)]
#[CoversClass(Permissions::class)]
#[CoversClass(AuditLogNavigation::class)]
#[CoversClass(TenancyNavigation::class)]
final class RequestTenantPermissionsTest extends WebTestCase
{
    use SignsIn;

    private const string TENANT_PAGE = self::APP . '/t/' . StubIdentityApi::TENANT_ID;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start('3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77', 'Alice Example');
        StubIdentityApi::start('cec7633c-828d-5577-8a4a-bbc0cc5aacfe', 'Alice Example');
        CapturedLog::clear();
        self::signIn($this->browser);
    }

    public function testAUserWhoHoldsThePermissionsSeesTheirEntriesAfterOneCallOfIdentity(): void
    {
        $page = $this->browser->request('GET', self::TENANT_PAGE);

        self::assertResponseIsSuccessful();
        self::assertSame(['Audit log', 'Access'], self::gatedEntries($page));
        self::assertCount(1, self::permissionRequests());
    }

    public function testAMemberWithoutThePermissionsSeesNeitherTheAuditLogNorTheRenameFormAndOpensTheSettingsToLeave(): void
    {
        StubIdentityApi::permissions(['can_view_tenant']);

        $page = $this->browser->request('GET', self::TENANT_PAGE);
        self::assertResponseIsSuccessful();
        self::assertSame([], self::gatedEntries($page));

        $settings = $this->browser->click($page->filter('[data-test="navigation"]')->selectLink('Settings')->link());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $settings->filter('form[data-test="rename-form"]'));
        self::assertSame('You may not change the settings of this tenant.', $settings->filter('[data-test="settings-not-permitted"]')->text());
        self::assertCount(1, $settings->filter('[data-test="leave-tenant"]'));
    }

    public function testEachPermissionShowsOnlyWhatItAllows(): void
    {
        StubIdentityApi::permissions(['can_view_tenant', 'can_view_audit_log']);

        $page = $this->browser->request('GET', self::TENANT_PAGE . '/settings');

        self::assertSame(['Audit log'], self::gatedEntries($page));
        self::assertCount(0, $page->filter('form[data-test="rename-form"]'));
    }

    public function testAWorkerAsksAgainInItsNextRequestAndKeepsNothingOfTheLast(): void
    {
        $this->browser->disableReboot();
        self::assertSame(['Audit log', 'Access'], self::gatedEntries($this->browser->request('GET', self::TENANT_PAGE)));

        StubIdentityApi::permissions(['can_view_tenant']);
        self::assertSame([], self::gatedEntries($this->browser->request('GET', self::TENANT_PAGE)));
        self::assertCount(2, self::permissionRequests());
    }

    public function testAPageOutsideATenantAsksNothing(): void
    {
        $page = $this->browser->request('GET', self::APP . '/');

        self::assertResponseIsSuccessful();
        self::assertSame([], self::gatedEntries($page));
        self::assertSame([], self::permissionRequests());
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function failures(): iterable
    {
        yield 'an error of identity' => [StubIdentityApi::problem(503, ['type' => 'service-unavailable', 'title' => 'Service Unavailable', 'status' => 503])];
        yield 'identity not reached' => [new MockResponse('', ['error' => 'Could not resolve host: api.test'])];
        yield 'an answer without a list' => [new MockResponse('{"permissions": "all"}', ['response_headers' => ['Content-Type' => 'application/json']])];
    }

    #[DataProvider('failures')]
    public function testAFailureOfIdentityShowsThePageWithoutWhatNeedsAPermissionAndLogsAWarning(MockResponse $answer): void
    {
        StubIdentityApi::answer('GET', StubIdentityApi::myPermissions(StubIdentityApi::TENANT_ID), $answer);

        $page = $this->browser->request('GET', self::TENANT_PAGE . '/settings');

        self::assertResponseIsSuccessful();
        self::assertSame([], self::gatedEntries($page));
        self::assertCount(0, $page->filter('form[data-test="rename-form"]'));
        self::assertCount(1, self::permissionRequests());
        $warnings = array_values(array_filter(CapturedLog::messages('warning'), static fn(string $message): bool => str_contains($message, 'permission')));
        self::assertCount(1, $warnings);
        self::assertStringStartsWith(sprintf('The page shows nothing that needs a permission, since identity did not answer which permissions the user holds in tenant %s: ', StubIdentityApi::TENANT_ID), $warnings[0]);
    }

    public function testAnotherRefusalOfIdentityIsTheErrorPageOfTheShellAfterOneCall(): void
    {
        StubIdentityApi::answer('GET', StubIdentityApi::myPermissions(StubIdentityApi::TENANT_ID), StubIdentityApi::problem(409, ['type' => 'tenant-provisioning', 'title' => 'Tenant provisioning', 'status' => 409]));

        $page = $this->browser->request('GET', self::TENANT_PAGE);

        self::assertCount(1, $page->filter('[data-test="shell-main"] [data-test="error-page"]'));
        self::assertSame([], self::gatedEntries($page));
        self::assertCount(1, self::permissionRequests());
    }

    public function testAMembershipThatIdentityRevokedLeavesTheTenantForTheLandingPage(): void
    {
        StubIdentityApi::answer('GET', StubIdentityApi::myPermissions(StubIdentityApi::TENANT_ID), StubIdentityApi::problem(403, ['type' => 'tenant-access-revoked', 'title' => 'Tenant access revoked', 'status' => 403, 'detail' => 'You are no member of this tenant.']));

        $this->browser->request('GET', self::TENANT_PAGE);

        self::assertResponseRedirects(self::APP . '/', 303);
    }

    /**
     * The labels of the entries of the sidebar that a permission shows.
     *
     * @return list<string>
     */
    private static function gatedEntries(Crawler $page): array
    {
        return array_values(array_filter(
            $page->filter('[data-test="navigation"] a[data-slot="sidebar-menu-button"]')->each(static fn(Crawler $entry): string => trim($entry->text())),
            static fn(string $label): bool => in_array($label, ['Access', 'Audit log'], true),
        ));
    }

    /**
     * @return list<array{method: string, url: string, headers: array<string, list<string>>, body: string}>
     */
    private static function permissionRequests(): array
    {
        return array_values(array_filter(StubIdentityApi::requests(), static fn(array $request): bool => str_ends_with((string) strtok($request['url'], '?'), '/me/permissions')));
    }
}
