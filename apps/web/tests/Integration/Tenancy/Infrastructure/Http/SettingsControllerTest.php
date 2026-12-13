<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Tenancy\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Problem\ConstraintCode;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Tenancy\Infrastructure\Http\HttpTenancyApi;
use GardenManager\Web\Tenancy\Infrastructure\Http\SettingsController;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * The settings of the tenant of the URL, which rename that tenant through identity.
 */
#[CoversClass(SettingsController::class)]
#[CoversClass(HttpTenancyApi::class)]
final class SettingsControllerTest extends WebTestCase
{
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string SOUTH = '01JF3Q7X8Y9Z0A1B2C3D4E5FBN';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
        StubIdentityApi::tenants([
            ['id' => StubIdentityApi::TENANT_ID, 'name' => 'North plots', 'status' => 'active'],
            ['id' => self::SOUTH, 'name' => 'South plots', 'status' => 'active'],
        ]);
        CapturedLog::clear();
        self::signIn($this->browser);
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testTheFormShowsTheNameOfTheTenantAndPostsToItsOwnUrl(): void
    {
        $page = $this->settings(StubIdentityApi::TENANT_ID);

        self::assertResponseIsSuccessful();
        self::assertSame('Settings', $page->filter('main h1')->text());
        self::assertSame('The settings of North plots.', $page->filter('[data-test="settings-tenant"]')->text());
        $form = $page->filter('form[data-test="rename-form"]');
        self::assertSame('/t/' . StubIdentityApi::TENANT_ID . '/settings', $form->attr('action'));
        self::assertSame('North plots', $form->filter('input#tenant_name')->attr('value'));
        self::assertSame(['tenant[name]', 'tenant[_token]'], $form->filter('input')->each(static fn(Crawler $input): string => (string) $input->attr('name')));
        self::assertSame(
            [['North plots', '/t/' . StubIdentityApi::TENANT_ID], ['Settings', null]],
            $page->filter('[data-test="breadcrumbs"] li[data-slot="breadcrumb-item"]')->each(static fn(Crawler $item): array => [trim($item->text()), $item->filter('a')->count() > 0 ? $item->filter('a')->attr('href') : null]),
        );
        self::assertSame('page', $page->filter('[data-test="navigation"] a[href="/t/' . StubIdentityApi::TENANT_ID . '/settings"]')->attr('aria-current'));
    }

    public function testRenamingSendsAMergePatchAndShowsTheNewName(): void
    {
        $form = $this->settings(StubIdentityApi::TENANT_ID)->filter('form[data-test="rename-form"]')->form();

        $this->browser->submit($form, ['tenant[name]' => 'North allotments']);

        self::assertResponseRedirects('/t/' . StubIdentityApi::TENANT_ID . '/settings', Response::HTTP_SEE_OTHER);
        $patch = StubIdentityApi::lastRequest();
        self::assertSame(['PATCH', StubIdentityApi::BASE_URI . 'v1/tenants/' . StubIdentityApi::TENANT_ID], [$patch['method'], $patch['url']]);
        self::assertSame(['application/merge-patch+json'], $patch['headers']['content-type'] ?? null);
        self::assertSame(['name' => 'North allotments'], json_decode($patch['body'], true));
        $page = $this->browser->followRedirect();
        self::assertSame([['success', 'The tenant was renamed.']], FlashToasts::typesAndTitles($page));
        self::assertSame('North allotments', $page->filter('input#tenant_name')->attr('value'));
        self::assertSame('North allotments', $page->filter('[data-test="current-tenant"]')->text());
    }

    public function testFormsOfTwoTenantsSubmittedAlternatelyEachRenameTheirOwnTenant(): void
    {
        $north = $this->settings(StubIdentityApi::TENANT_ID)->filter('form[data-test="rename-form"]')->form();
        $south = $this->settings(self::SOUTH)->filter('form[data-test="rename-form"]')->form();

        foreach ([[$north, 'North 1'], [$south, 'South 1'], [$north, 'North 2'], [$south, 'South 2']] as [$form, $name]) {
            $this->browser->submit($form, ['tenant[name]' => $name]);
            self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        }

        self::assertSame(['North 2', 'South 2'], array_column(StubIdentityApi::currentTenants(), 'name'));
    }

    public function testAViolationShowsAtTheName(): void
    {
        StubIdentityApi::answer('PATCH', StubIdentityApi::BASE_URI . 'v1/tenants/' . StubIdentityApi::TENANT_ID, StubIdentityApi::problem(422, ['type' => 'validation-failed', 'title' => 'Validation failed', 'status' => 422, 'violations' => [
            ['propertyPath' => 'name', 'code' => ConstraintCode::TooLong->value, 'message' => 'This value is too long.'],
        ]]));
        $form = $this->settings(StubIdentityApi::TENANT_ID)->filter('form[data-test="rename-form"]')->form();

        $page = $this->browser->submit($form, ['tenant[name]' => str_repeat('a', 256)]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('This value is too long.', $page->filter('#tenant_name_error')->text());
    }

    private function settings(string $tenant): Crawler
    {
        return $this->browser->request('GET', self::APP . '/t/' . $tenant . '/settings');
    }
}
