<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Tenancy\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Problem\ConstraintCode;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Tenancy\Infrastructure\Form\NameAndKeyType;
use GardenManager\Web\Tenancy\Infrastructure\Http\CreateOrganizationController;
use GardenManager\Web\Tenancy\Infrastructure\Http\CreateTenantController;
use GardenManager\Web\Tenancy\Infrastructure\Http\Fields;
use GardenManager\Web\Tenancy\Infrastructure\Http\HttpTenancyApi;
use GardenManager\Web\Tenancy\Infrastructure\Presentation\TenancyProblemTypes;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * A new organization and its first tenant, created through identity with an idempotency key per form, with the
 * violations of identity at their fields.
 */
#[CoversClass(CreateOrganizationController::class)]
#[CoversClass(CreateTenantController::class)]
#[CoversClass(NameAndKeyType::class)]
#[CoversClass(Fields::class)]
#[CoversClass(HttpTenancyApi::class)]
#[CoversClass(TenancyProblemTypes::class)]
final class CreateOrganizationAndTenantTest extends WebTestCase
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
        CapturedLog::clear();
        self::signIn($this->browser);
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testAnOrganizationThenItsFirstTenantLeadIntoTheNewTenant(): void
    {
        $page = $this->browser->request('GET', self::APP . '/organizations/new');
        self::assertResponseIsSuccessful();
        $form = $page->filter('form[data-test="organization-form"]');
        self::assertSame('Name of the organization*', $form->filter('label[for="organization_name"]')->text());
        self::assertSame('255', $form->filter('input#organization_name')->attr('maxlength'));
        $key = (string) $form->filter('input[type="hidden"][name="organization[idempotencyKey]"]')->attr('value');
        self::assertTrue(Uuid::isValid($key));

        $this->browser->submit($form->form(), ['organization[name]' => 'Riverside Allotments']);

        self::assertResponseRedirects('/organizations/' . StubIdentityApi::ORGANIZATION_ID . '/tenants/new', Response::HTTP_SEE_OTHER);
        $created = StubIdentityApi::lastRequest();
        self::assertSame(['POST', StubIdentityApi::ORGANIZATIONS], [$created['method'], $created['url']]);
        self::assertSame(['name' => 'Riverside Allotments'], json_decode($created['body'], true));
        self::assertSame([$key], $created['headers']['idempotency-key'] ?? null);

        $page = $this->browser->followRedirect();
        self::assertSame([['success', 'The organization was created. Now add its first tenant.']], FlashToasts::typesAndTitles($page));
        $form = $page->filter('form[data-test="tenant-form"]');
        $tenantKey = (string) $form->filter('input[name="tenant[idempotencyKey]"]')->attr('value');
        self::assertNotSame($key, $tenantKey);

        $this->browser->submit($form->form(), ['tenant[name]' => 'North plots']);

        self::assertResponseRedirects('/t/' . StubIdentityApi::CREATED_TENANT_ID, Response::HTTP_SEE_OTHER);
        $created = StubIdentityApi::lastRequest();
        self::assertSame(['POST', StubIdentityApi::ORGANIZATIONS . '/' . StubIdentityApi::ORGANIZATION_ID . '/tenants'], [$created['method'], $created['url']]);
        self::assertSame(['name' => 'North plots'], json_decode($created['body'], true));
        self::assertSame([$tenantKey], $created['headers']['idempotency-key'] ?? null);
        $tenant = $this->browser->followRedirect();
        self::assertSame('North plots', $tenant->filter('[data-test="tenant-name"]')->text());
        self::assertSame([['success', 'The tenant was created.']], FlashToasts::typesAndTitles($tenant));
    }

    public function testAViolationOfIdentityShowsAtItsFieldAndTheFormKeepsItsKey(): void
    {
        StubIdentityApi::answer('POST', StubIdentityApi::ORGANIZATIONS, StubIdentityApi::problem(422, ['type' => 'validation-failed', 'title' => 'Validation failed', 'status' => 422, 'violations' => [
            ['propertyPath' => 'name', 'code' => ConstraintCode::IsBlank->value, 'message' => 'This value should not be blank.'],
        ]]));
        $form = $this->browser->request('GET', self::APP . '/organizations/new')->filter('form[data-test="organization-form"]');
        $key = (string) $form->filter('input[name="organization[idempotencyKey]"]')->attr('value');

        $page = $this->browser->submit($form->form(), ['organization[name]' => ' ']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('This field is required.', $page->filter('#organization_name_error[data-slot="field-error"]')->text());
        self::assertSame('true', $page->filter('input#organization_name')->attr('aria-invalid'));
        self::assertSame($key, $page->filter('input[name="organization[idempotencyKey]"]')->attr('value'));
    }

    public function testACellThatRefusesNewOrganizationsSaysSoAtTheForm(): void
    {
        StubIdentityApi::answer('POST', StubIdentityApi::ORGANIZATIONS, StubIdentityApi::problem(403, ['type' => 'organization-creation-not-allowed', 'title' => 'Organization creation not allowed', 'status' => 403]));
        $form = $this->browser->request('GET', self::APP . '/organizations/new')->filter('form[data-test="organization-form"]');

        $page = $this->browser->submit($form->form(), ['organization[name]' => 'Riverside Allotments']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('You cannot create an organization in this installation.', $page->filter('[data-test="form-errors"]')->text());
    }

    public function testAnUnknownOrganizationIsTheNotFoundPage(): void
    {
        $path = '/v1/organizations/' . StubIdentityApi::ORGANIZATION_ID . '/tenants';
        StubIdentityApi::answer('POST', StubIdentityApi::BASE_URI . ltrim($path, '/'), StubIdentityApi::problem(404, ['type' => 'organization-not-found', 'title' => 'Organization not found', 'status' => 404]));
        $form = $this->browser->request('GET', self::APP . '/organizations/' . StubIdentityApi::ORGANIZATION_ID . '/tenants/new')->filter('form[data-test="tenant-form"]');

        $page = $this->browser->submit($form->form(), ['tenant[name]' => 'North plots']);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame('This organization does not exist.', $page->filter('[data-test="error-page"] [data-test="error-message"]')->text());
    }

    public function testAnOrganizationIdThatIsNoUlidIsNotFound(): void
    {
        $this->browser->request('GET', self::APP . '/organizations/riverside/tenants/new');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testTheFormsOfferNothingToChooseFromBeyondTheirName(): void
    {
        $page = $this->browser->request('GET', self::APP . '/organizations/' . StubIdentityApi::ORGANIZATION_ID . '/tenants/new');

        self::assertSame(
            ['tenant[name]', 'tenant[idempotencyKey]', 'tenant[_token]'],
            $page->filter('form[data-test="tenant-form"] input')->each(static fn(Crawler $input): string => (string) $input->attr('name')),
        );
        self::assertSame('Such as the name of the garden or the district.', $page->filter('#tenant_name_help')->text());
    }
}
