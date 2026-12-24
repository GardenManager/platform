<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Tenancy\Application\View\MembershipExit;
use GardenManager\Web\Tenancy\Infrastructure\Form\LeaveTenantType;
use GardenManager\Web\Tenancy\Infrastructure\Http\HttpTenancyApi;
use GardenManager\Web\Tenancy\Infrastructure\Http\LeaveTenantController;
use GardenManager\Web\Tenancy\Infrastructure\Http\MyMembership;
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
 * The membership of the signed-in user on the settings of a tenant, which they end there.
 */
#[CoversClass(LeaveTenantController::class)]
#[CoversClass(LeaveTenantType::class)]
#[CoversClass(MyMembership::class)]
#[CoversClass(MembershipExit::class)]
#[CoversClass(HttpTenancyApi::class)]
final class LeaveTenantControllerTest extends WebTestCase
{
    use SignsIn;

    private const string ALICE = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const string SOUTH = '01JF3Q7X8Y9Z0A1B2C3D4E5FBN';
    private const string SETTINGS = '/t/' . StubIdentityApi::TENANT_ID . '/settings';
    private const string LEAVE = '/t/' . StubIdentityApi::TENANT_ID . '/leave';
    private const string MY_MEMBERSHIP = StubIdentityApi::MY_TENANTS . '/' . StubIdentityApi::TENANT_ID;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start('3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77', 'Alice Example');
        StubIdentityApi::start(self::ALICE, 'Alice Example');
        StubIdentityApi::tenants([
            ['id' => StubIdentityApi::TENANT_ID, 'name' => 'North plots', 'status' => 'active'],
            ['id' => self::SOUTH, 'name' => 'South plots', 'status' => 'active'],
        ]);
        StubGroupApi::joinTenant(self::ALICE, 'Alice Example');
        CapturedLog::clear();
        self::signIn($this->browser);
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testAMemberWithoutAnyPermissionLeavesAndLandsOnTheirOtherTenants(): void
    {
        StubIdentityApi::permissions(['can_view_tenant']);
        $page = $this->settings();
        self::assertSame(['You are a member of North plots. You can leave at any time.'], self::texts($page, 'membership-text'));
        self::assertSame('Leave North plots?', $page->filter('[data-test="leave-dialog"] [data-slot="dialog-title"]')->text());
        self::assertSame(
            'You lose access to the tenant at once, with every group and role you have in it, and need a new invitation to come back. An open invitation for your email address is revoked.',
            $page->filter('[data-test="leave-dialog"] [data-slot="dialog-description"]')->text(),
        );
        self::assertSame([], array_filter(array_column(StubIdentityApi::requests(), 'url'), static fn(string $url): bool => str_contains($url, '/members') || str_contains($url, '/owners')), 'The page asks nothing that a plain member may not read.');
        self::assertSame(StubIdentityApi::TENANT_ID, Valkey::connect()->get(LastUsedTenant::PREFIX . self::ALICE));

        $this->browser->submit($page->filter('form[data-test="leave-form"]')->form());

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
        $request = StubIdentityApi::lastRequest();
        self::assertSame(['DELETE', self::MY_MEMBERSHIP, ''], [$request['method'], $request['url'], $request['body']]);
        self::assertFalse(Valkey::connect()->get(LastUsedTenant::PREFIX . self::ALICE), 'The next login does not enter the tenant.');
        $landing = $this->browser->followRedirect();
        self::assertSame([['success', 'You left North plots.']], FlashToasts::typesAndTitles($landing));
        self::assertSame(['South plots'], self::texts($landing, 'tenant-link'));
        $this->browser->request('GET', self::APP . self::SETTINGS);
        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
    }

    public function testWhoLeavesATenantAfterOpeningAnotherOneInAnotherTabDoesNotEnterItAgain(): void
    {
        StubIdentityApi::permissions(['can_view_tenant']);
        $form = $this->settings()->filter('form[data-test="leave-form"]')->form();
        $this->browser->request('GET', self::APP . '/t/' . self::SOUTH);
        $reported = StubIdentityApi::reportedSwitches();

        $this->browser->submit($form);

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
        self::assertSame($reported, StubIdentityApi::reportedSwitches());
    }

    public function testWhoLeavesTheirOnlyTenantLandsOnTheOnboardingWithTheToast(): void
    {
        StubIdentityApi::tenants([['id' => StubIdentityApi::TENANT_ID, 'name' => 'North plots', 'status' => 'active']]);
        StubIdentityApi::permissions(['can_view_tenant']);

        $this->leave();

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
        $this->browser->followRedirect();
        self::assertResponseRedirects('/welcome');
        $welcome = $this->browser->followRedirect();
        self::assertCount(1, $welcome->filter('[data-test="onboarding"]'));
        self::assertSame([['success', 'You left North plots.']], FlashToasts::typesAndTitles($welcome));
    }

    public function testTheOnlyOwnerReadsWhyTheyStayAndWhereTheyHandTheTenantOver(): void
    {
        StubGroupApi::lastOwner(self::ALICE);

        $page = $this->settings();

        self::assertSame(['You are the only owner of North plots, and a tenant always keeps one. Make another member an owner or transfer the ownership to them, then you can leave.'], self::texts($page, 'membership-text'));
        self::assertSame('/t/' . StubIdentityApi::TENANT_ID . '/members', $page->filter('[data-test="open-members"]')->attr('href'));
        self::assertCount(0, $page->filter('[data-test="leave-tenant"], [data-test="leave-form"]'));
    }

    public function testAnOwnerLeavesWhileAnotherOneStaysAndIsRefusedOnceTheyAreTheLast(): void
    {
        StubGroupApi::own(self::ALICE, StubGroupApi::SAM);
        $form = $this->settings()->filter('form[data-test="leave-form"]')->form();
        StubGroupApi::lastOwner(self::ALICE);

        $this->browser->submit($form);

        self::assertResponseRedirects(self::SETTINGS, Response::HTTP_SEE_OTHER);
        $page = $this->browser->followRedirect();
        self::assertSame([['error', 'This is the last owner of the tenant. Make someone else an owner first.']], FlashToasts::typesAndTitles($page));
        self::assertCount(1, $page->filter('[data-test="open-members"]'));

        StubGroupApi::own(self::ALICE, StubGroupApi::SAM);
        $this->leave();
        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
    }

    public function testAnAdminOfTheOrganizationReadsThatTheyKeepTheTenantAndThenHasNothingToLeave(): void
    {
        StubGroupApi::administer(self::ALICE);
        $page = $this->settings();
        self::assertSame(
            'Your membership goes, with every group and role you have in the tenant, but you are an admin of the organization and can still open and manage it. An open invitation for your email address is revoked.',
            $page->filter('[data-test="leave-dialog"] [data-slot="dialog-description"]')->text(),
        );

        $this->browser->submit($page->filter('form[data-test="leave-form"]')->form());

        $landing = $this->browser->followRedirect();
        self::assertSame(['North plots', 'South plots'], self::texts($landing, 'tenant-link'));
        self::assertSame(['Organization admin', 'Member'], self::texts($landing, 'tenant-access'));
        $page = $this->settings();
        self::assertSame(['You are not a member of North plots. You open it as an admin of its organization, so there is nothing to leave.'], self::texts($page, 'membership-text'));
        self::assertCount(0, $page->filter('[data-test="leave-tenant"], [data-test="leave-form"], [data-test="open-members"]'));
        self::assertCount(1, $page->filter('form[data-test="rename-form"]'));
    }

    public function testAnAdminOfTheOrganizationWhoLeftInAnotherTabReadsThatTheMembershipEnded(): void
    {
        StubGroupApi::administer(self::ALICE);
        $form = $this->settings()->filter('form[data-test="leave-form"]')->form();
        $this->leave();

        $this->browser->submit($form);

        self::assertResponseRedirects(self::SETTINGS, Response::HTTP_SEE_OTHER);
        $page = $this->browser->followRedirect();
        self::assertContains(['error', 'The membership in the tenant has already ended.'], FlashToasts::typesAndTitles($page));
        self::assertCount(0, $page->filter('[data-test="leave-form"]'));
    }

    public function testAMembershipThatEndsWhileThePageLoadsLeavesNothingToLeave(): void
    {
        StubGroupApi::leaveTenant(self::ALICE);

        $page = $this->settings();

        self::assertStringStartsWith('You are not a member of North plots.', $page->filter('[data-test="membership-text"]')->text());
        self::assertCount(0, $page->filter('[data-test="leave-form"]'));
    }

    public function testARequestThatTheFormDidNotSendLeavesNothing(): void
    {
        $this->browser->request('POST', self::APP . self::LEAVE, server: ['HTTP_ORIGIN' => self::APP]);
        self::assertResponseRedirects(self::SETTINGS, Response::HTTP_SEE_OTHER);
        self::assertSame([['error', 'This could not be done. Reload the page and try again.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));

        $this->browser->request('POST', self::APP . self::LEAVE, [LeaveTenantType::NAME => ['_token' => 'forged']], server: ['HTTP_ORIGIN' => 'https://elsewhere.test']);
        self::assertResponseRedirects(self::SETTINGS, Response::HTTP_SEE_OTHER);

        self::assertNotContains(self::MY_MEMBERSHIP, array_column(StubIdentityApi::requests(), 'url'));
    }

    private function leave(): void
    {
        $this->browser->submit($this->settings()->filter('form[data-test="leave-form"]')->form());
    }

    private function settings(): Crawler
    {
        $page = $this->browser->request('GET', self::APP . self::SETTINGS);
        self::assertResponseIsSuccessful();

        return $page;
    }

    /**
     * @return list<string>
     */
    private static function texts(Crawler $page, string $test): array
    {
        return $page->filter(sprintf('[data-test="%s"]', $test))->each(static fn(Crawler $element): string => $element->text());
    }
}
