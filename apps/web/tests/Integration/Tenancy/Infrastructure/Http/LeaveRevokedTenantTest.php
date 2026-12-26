<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Tenancy\Infrastructure\Http\LeaveRevokedTenant;
use GardenManager\Web\Tenancy\Infrastructure\Http\OpenedPages;
use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubAuditApi;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Redis;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * A call of a service API that the membership gate refuses, from a page, a form and a Live Component of a tenant whose
 * membership was revoked, leads back to the landing page with a warning, and the tenant is no longer the last-used one.
 */
#[CoversClass(LeaveRevokedTenant::class)]
#[CoversClass(OpenedPages::class)]
final class LeaveRevokedTenantTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string TENANT = StubIdentityApi::TENANT_ID;
    private const string AUDIT_LOG = self::APP . '/t/' . self::TENANT . '/audit-log';
    private const string WARNING = 'That tenant is not available to you. Choose one of yours.';

    private KernelBrowser $browser;
    private Redis $redis;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->redis = Valkey::connect();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
        StubAuditApi::start();
        CapturedLog::clear();
        self::signIn($this->browser);
        $this->redis->setex(LastUsedTenant::PREFIX . self::PRINCIPAL_ID, 600, self::TENANT);
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testAPageWhoseCallIsRefusedLeadsToTheLandingPageWithAWarningAndForgetsTheTenant(): void
    {
        StubAuditApi::answer(self::TENANT, self::revoked());

        $this->browser->request('GET', self::AUDIT_LOG);

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
        self::assertFalse($this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
        self::assertSame([['warning', self::WARNING]], array_slice(FlashToasts::typesAndTitles($this->browser->followRedirect()), 0, 1));
        $notices = CapturedLog::messages('notice');
        self::assertCount(1, $notices);
        self::assertStringStartsWith(sprintf('A service API refused the tenant %s to the user; web returns to the landing page: GET %s', self::TENANT, StubAuditApi::entriesUrl(self::TENANT)), $notices[0]);
        self::assertStringEndsWith('answered 403 tenant-access-revoked: You are no member of this tenant.', $notices[0]);
    }

    #[TestWith([403, 'tenant-suspended', 'That tenant is suspended. Ask the people who run this installation when it will be available again.'])]
    #[TestWith([410, 'tenant-deleting', 'That tenant is being deleted.'])]
    public function testATenantThatIsNoMoreActiveLeadsToTheLandingPageWithItsReason(int $status, string $type, string $warning): void
    {
        StubAuditApi::answer(self::TENANT, StubIdentityApi::problem($status, ['type' => $type, 'title' => 'Refused', 'status' => $status]));

        $this->browser->request('GET', self::AUDIT_LOG);

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
        self::assertFalse($this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
        self::assertSame([['warning', $warning]], array_slice(FlashToasts::typesAndTitles($this->browser->followRedirect()), 0, 1));
    }

    public function testATenantWhoseCallIsRefusedOnTheFirstPageWasNotEntered(): void
    {
        $this->redis->del(LastUsedTenant::PREFIX . self::PRINCIPAL_ID);
        StubAuditApi::answer(self::TENANT, self::revoked());

        $this->browser->request('GET', self::AUDIT_LOG);

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
        self::assertSame([], StubIdentityApi::reportedSwitches());
    }

    public function testAFormWhoseCallIsRefusedLeadsToTheLandingPage(): void
    {
        $form = $this->browser->request('GET', self::APP . '/t/' . self::TENANT . '/settings')->filter('form[data-test="rename-form"]')->form();
        StubIdentityApi::answer('PATCH', StubIdentityApi::BASE_URI . 'v1/tenants/' . self::TENANT, self::revoked());

        $this->browser->submit($form, ['tenant[name]' => 'North allotments']);

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
        self::assertFalse($this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
    }

    public function testALiveComponentWhoseCallIsRefusedVisitsTheLandingPageAndForgetsTheTenantOfTheCall(): void
    {
        $table = $this->createLiveComponent('DesignSystem:DataTable', [
            'source' => 'audit_log.entries',
            'parameters' => ['tenant' => self::TENANT],
        ], $this->browser);
        $props = json_decode((string) $table->render()->crawler()->filter('[data-live-props-value]')->attr('data-live-props-value'), true, flags: JSON_THROW_ON_ERROR);
        $router = self::getContainer()->get(UrlGeneratorInterface::class);
        self::assertInstanceOf(UrlGeneratorInterface::class, $router);
        StubAuditApi::answer(self::TENANT, self::revoked());
        $this->browser->catchExceptions(true);

        $this->browser->request(
            'POST',
            self::APP . $router->generate('ux_live_component', ['_live_component' => 'DesignSystem:DataTable']),
            ['data' => json_encode(['props' => $props], JSON_THROW_ON_ERROR)],
            server: ['HTTP_ACCEPT' => 'application/vnd.live-component+html'],
        );

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertResponseHeaderSame('X-Live-Redirect', '1');
        self::assertResponseHeaderSame('Location', '/');
        self::assertFalse($this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
    }

    public function testAPrefetchFromAPageOutsideTheTenantLeadsToTheLandingPageAndChangesNothing(): void
    {
        StubAuditApi::answer(self::TENANT, self::revoked());

        $this->browser->request('GET', self::AUDIT_LOG, server: ['HTTP_X_SEC_PURPOSE' => 'prefetch', 'HTTP_REFERER' => self::APP . '/']);

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
        self::assertSame(self::TENANT, $this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
        self::assertSame([], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testAPrefetchFromAPageOfTheSameTenantCountsAsOpenedSinceTurboShowsItOnTheClick(): void
    {
        StubAuditApi::answer(self::TENANT, self::revoked());

        $this->browser->request('GET', self::AUDIT_LOG, server: [
            'HTTP_X_SEC_PURPOSE' => 'prefetch',
            'HTTP_REFERER' => self::APP . '/t/' . self::TENANT,
        ]);

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
        self::assertFalse($this->redis->get(LastUsedTenant::PREFIX . self::PRINCIPAL_ID));
        self::assertSame([['warning', self::WARNING]], array_slice(FlashToasts::typesAndTitles($this->browser->followRedirect()), 0, 1));
    }

    private static function revoked(): MockResponse
    {
        return StubAuditApi::problem(403, ['type' => 'tenant-access-revoked', 'title' => 'Tenant access revoked', 'status' => 403, 'detail' => 'You are no member of this tenant.']);
    }
}
