<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Tenancy\Exception\TenantNotAvailable;
use GardenManager\Platform\Tenancy\Http\TenantResolver;
use GardenManager\Platform\Tenancy\Http\TenantStatusGate;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Ulid;

/**
 * The TenantContext of web, through the tenancy probe of the test environment.
 */
#[CoversClass(TenantResolver::class)]
final class TenantContextTest extends WebTestCase
{
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string NAME = 'Alice Example';
    private const string NOT_FOUND = 'What you are looking for does not exist or was removed.';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, self::NAME);
        StubIdentityApi::start(self::PRINCIPAL_ID, self::NAME);
        CapturedLog::clear();
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testATenantScopedPageExposesTheTenantOfTheUrl(): void
    {
        self::signIn($this->browser);
        $tenant = self::tenantOfTheUser();

        self::assertSame(['tenantId' => $tenant], $this->probe('/t/' . $tenant . '/tenancy-probe'));
    }

    public function testTheStatusOfTheTenantIsLeftToTheApisWebCalls(): void
    {
        self::assertFalse(self::getContainer()->has(TenantStatusGate::class));
    }

    #[TestWith(['garden'])]
    #[TestWith(['01jg2zd8a9b7c6d5e4f3g2h1j0'])]
    #[TestWith(['0193f6b8-a1b2-7c3d-8e4f-5a6b7c8d9e0f'])]
    public function testAMalformedTenantIsThe404PageInTheAppShell(string $tenant): void
    {
        self::signIn($this->browser);

        $page = $this->browser->request('GET', self::APP . '/t/' . $tenant . '/tenancy-probe');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(self::NOT_FOUND, $page->filter('[data-test="shell-main"] [data-test="error-page"] [data-test="error-message"]')->text());
    }

    public function testAVisitorSignsInBeforeLearningAnythingAboutTheTenant(): void
    {
        $this->browser->request('GET', self::APP . '/t/garden/tenancy-probe');

        self::authorizationRequest($this->browser->getResponse());
    }

    public function testReadingTheTenantOnATenantLessPageThrowsTheDedicatedException(): void
    {
        self::signIn($this->browser);

        self::assertSame([
            'tenantId' => null,
            'exception' => TenantNotAvailable::class,
            'message' => 'The route "test_tenancy_probe_tenant_less" is tenant-less, so there is no tenant to read (The tenancy probe of a tenant-less route.).',
        ], $this->probe('/tenancy-probe'));
    }

    public function testTheSecondRequestOfAWorkerNeverSeesTheTenantOfTheFirst(): void
    {
        $this->browser->disableReboot();
        self::signIn($this->browser);
        $first = self::tenantOfTheUser();
        $second = self::tenantOfTheUser();

        self::assertSame(['tenantId' => $first], $this->probe('/t/' . $first . '/tenancy-probe'));
        self::assertSame(['tenantId' => $second], $this->probe('/t/' . $second . '/tenancy-probe'));
        self::assertSame(TenantNotAvailable::class, $this->probe('/tenancy-probe')['exception'] ?? null);
    }

    public function testTheRedirectOfATrailingSlashLeavesTheRouteOfATenantLessPageWorking(): void
    {
        $this->browser->disableReboot();

        $this->browser->request('GET', self::APP . '/_components/');
        self::assertResponseRedirects(self::APP . '/_components', Response::HTTP_MOVED_PERMANENTLY);
        $this->browser->request('GET', self::APP . '/_components');
        self::assertResponseIsSuccessful();
    }

    /**
     * A new tenant in which the user has a membership, as the tenant page of web needs.
     */
    private static function tenantOfTheUser(): string
    {
        $tenant = (string) new Ulid();
        StubIdentityApi::tenants([...StubIdentityApi::currentTenants(), ['id' => $tenant, 'name' => 'Plot ' . $tenant, 'status' => 'active']]);

        return $tenant;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function probe(string $path): array
    {
        $this->browser->request('GET', self::APP . $path);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
