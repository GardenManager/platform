<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Access\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Access\Infrastructure\Http\AssignRoleController;
use GardenManager\Web\Access\Infrastructure\Http\MemberController;
use GardenManager\Web\Access\Infrastructure\Http\MemberPages;
use GardenManager\Web\Access\Infrastructure\Http\MemberRoleCandidatesController;
use GardenManager\Web\Access\Infrastructure\Http\MembersController;
use GardenManager\Web\Access\Infrastructure\Http\UnassignRoleController;
use GardenManager\Web\Access\Infrastructure\Navigation\AccessNavigation;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessTexts;
use GardenManager\Web\Access\Infrastructure\Table\MembersTable;
use GardenManager\Web\Access\Infrastructure\Table\RoleCandidatesTable;
use GardenManager\Web\Access\Infrastructure\Twig\AccessTextsExtension;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubGroupApi;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\StubRoleApi;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * The pages of the members of a tenant over StubRoleApi: the list, a member with its roles and permissions and where they
 * come from, and the choice of a role for the member.
 */
#[CoversClass(MembersController::class)]
#[CoversClass(MemberController::class)]
#[CoversClass(MemberRoleCandidatesController::class)]
#[CoversClass(AssignRoleController::class)]
#[CoversClass(UnassignRoleController::class)]
#[CoversClass(MemberPages::class)]
#[CoversClass(AccessNavigation::class)]
#[CoversClass(MembersTable::class)]
#[CoversClass(RoleCandidatesTable::class)]
#[CoversClass(AccessTextsExtension::class)]
#[CoversClass(AccessTexts::class)]
final class MemberPagesTest extends WebTestCase
{
    use SignsIn;

    private const string TENANT = '/t/' . StubIdentityApi::TENANT_ID;
    private const string MEMBERS = self::TENANT . '/members';
    private const string SAM = self::MEMBERS . '/' . StubGroupApi::SAM;
    private const string CANDIDATES = self::SAM . '/roles/assign';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start('3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77', 'Alice Example');
        StubIdentityApi::start('cec7633c-828d-5577-8a4a-bbc0cc5aacfe', 'Alice Example');
        CapturedLog::clear();
        self::signIn($this->browser);
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testTheListShowsTheMembersAndIsThePageOfTheEntryOfTheNavigation(): void
    {
        $page = $this->get(self::MEMBERS);

        self::assertResponseIsSuccessful();
        self::assertSame([['Sam Moss', 'sam@example.com', 'Member'], ['kim@example.com', 'kim@example.com', 'Member']], $page->filter('tbody tr')->each(static fn(Crawler $row): array => $row->filter('td')->each(static fn(Crawler $cell): string => $cell->text())));
        self::assertSame(self::SAM, $page->filter('[data-test="member-link"]')->first()->attr('href'));
        self::assertSame(['Access'], $page->filter('[data-test="navigation"] a[aria-current="page"]')->each(static fn(Crawler $entry): string => $entry->text()));
        self::assertSame([['Members', 'page'], ['Groups', null], ['Roles', null]], $page->filter('[data-test="access-tabs"] a')->each(static fn(Crawler $tab): array => [$tab->text(), $tab->attr('aria-current')]));
        $this->get(self::MEMBERS . '?cursor=page-9');
        self::assertResponseRedirects(self::MEMBERS, Response::HTTP_SEE_OTHER);
    }

    public function testAMemberShowsEveryPermissionWithTheRolesAndGroupsItComesFrom(): void
    {
        StubGroupApi::join(StubGroupApi::SAM);
        StubRoleApi::assign(StubRoleApi::ROLE_ID, StubGroupApi::SAM);
        StubRoleApi::assign(StubRoleApi::ADMINISTRATOR, StubGroupApi::GROUP_ID);

        $page = $this->get(self::SAM);

        self::assertResponseIsSuccessful();
        self::assertSame(['Sam Moss', 'sam@example.com', 'Member'], [$page->filter('main h1')->text(), $page->filter('[data-test="member-email"]')->text(), $page->filter('[data-test="membership"]')->text()]);
        self::assertSame(['Greeters Remove Greeters', 'Administrator through the group Pruners'], $page->filter('[data-test="held-role"]')->each(static fn(Crawler $role): string => $role->text()));
        $administrator = 'Role Administrator, through the group Pruners';
        self::assertSame([
            ['Open the tenant', ['Member of the tenant']],
            ['Manage members', ['Role Greeters', $administrator]],
            ['Manage groups', [$administrator]],
            ['Manage roles', [$administrator]],
            ['See the audit log', [$administrator]],
        ], $page->filter('[data-test="permission"]')->each(static fn(Crawler $row): array => [$row->filter('td')->first()->text(), $row->filter('[data-test="permission-source"]')->each(static fn(Crawler $source): string => $source->text())]));
        self::assertSame([['North plots', self::TENANT], ['Members', self::MEMBERS], ['Sam Moss', null]], $page->filter('[data-test="breadcrumbs"] li[data-slot="breadcrumb-item"]')->each(static fn(Crawler $item): array => [trim($item->text()), $item->filter('a')->count() > 0 ? $item->filter('a')->attr('href') : null]));
    }

    public function testAnOwnerAndAnAdminOfTheOrganizationShowWhyTheyMayDoEverything(): void
    {
        $source = static fn(string $type): array => ['type' => $type, 'role' => null, 'group' => null];
        StubIdentityApi::answer('GET', sprintf('%sv1/tenants/%s/members/%s', StubIdentityApi::BASE_URI, StubIdentityApi::TENANT_ID, StubGroupApi::SAM), StubGroupApi::json([
            'userId' => StubGroupApi::SAM, 'displayName' => null, 'email' => null, 'role' => 'owner', 'roles' => [],
            'permissions' => [['permission' => 'can_manage_tenant', 'sources' => [$source('owner'), $source('organization-admin')]], ['permission' => 'can_dig', 'sources' => [$source('spade')]]],
        ]));

        $page = $this->get(self::SAM);

        self::assertSame([StubGroupApi::SAM, 'Owner'], [$page->filter('main h1')->text(), $page->filter('[data-test="membership"]')->text()]);
        self::assertStringContainsString('No role is assigned to this member.', $page->filter('[data-test="held-roles"]')->text());
        self::assertSame(['Change the settings of the tenant Owner of the tenantAdmin of the organization', 'can_dig spade'], $page->filter('[data-test="permission"]')->each(static fn(Crawler $row): string => $row->text()), 'What web does not know yet shows as it is.');
    }

    public function testARoleIsAssignedToTheMemberAndTakenBackOnItsPage(): void
    {
        $page = $this->get(self::CANDIDATES);
        self::assertStringContainsString('These roles are not assigned to Sam Moss yet.', $page->filter('main')->text());
        self::assertSame(['Assign Administrator', 'Assign Auditor'], $page->filter('form[data-test="assign-role"] button')->each(static fn(Crawler $button): string => $button->text()));

        $this->browser->submit($page->filter(sprintf('form[data-id="%s"]', StubRoleApi::AUDITOR))->form());

        self::assertResponseRedirects(self::CANDIDATES, Response::HTTP_SEE_OTHER);
        self::assertSame([StubGroupApi::SAM], StubRoleApi::assigneesOf(StubRoleApi::AUDITOR));
        $page = $this->browser->followRedirect();
        self::assertSame([['success', 'The role is assigned.']], FlashToasts::typesAndTitles($page));
        self::assertSame(['Assign Administrator', 'Assign Greeters'], $page->filter('form[data-test="assign-role"] button')->each(static fn(Crawler $button): string => $button->text()));
        self::assertSame(self::SAM, $page->filter('[data-test="done"]')->attr('href'));

        $this->browser->submit($this->get(self::SAM)->filter('form[data-test="unassign-role"]')->form());
        self::assertResponseRedirects(self::SAM, Response::HTTP_SEE_OTHER);
        self::assertSame([], StubRoleApi::assigneesOf(StubRoleApi::AUDITOR));
        self::assertSame([['success', 'The role is no longer assigned.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));

        $this->get(self::CANDIDATES . '?cursor=page-5');
        self::assertResponseRedirects(self::CANDIDATES, Response::HTTP_SEE_OTHER);
    }

    public function testWhoDoesNotManageTheRolesSeesTheMemberWithoutTheActionsOfARole(): void
    {
        StubIdentityApi::permissions(['can_view_tenant', 'can_view_members', 'can_manage_members']);
        StubRoleApi::assign(StubRoleApi::ROLE_ID, StubGroupApi::SAM);

        $page = $this->get(self::SAM);

        self::assertResponseIsSuccessful();
        self::assertSame(['Greeters'], $page->filter('[data-test="held-role"]')->each(static fn(Crawler $role): string => $role->text()));
        self::assertCount(0, $page->filter('[data-test="assign-roles"], [data-test="unassign-role"], [data-test="held-role"] a'));
        self::assertSame(['Members'], $this->get(self::MEMBERS)->filter('[data-test="access-tabs"] a')->each(static fn(Crawler $tab): string => $tab->text()));
        $this->get(self::CANDIDATES);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAnActionOnAMemberWhoLeftMeanwhileReturnsToTheMembersWithAToast(): void
    {
        StubRoleApi::assign(StubRoleApi::ROLE_ID, StubGroupApi::SAM);
        $assign = $this->get(self::CANDIDATES)->filter('form[data-test="assign-role"]')->first()->form();
        $unassign = $this->get(self::SAM)->filter('form[data-test="unassign-role"]')->form();
        StubGroupApi::leaveTenant(StubGroupApi::SAM);
        StubRoleApi::forget(StubGroupApi::SAM);

        foreach ([[$assign, 'This user is no longer a member of the tenant.'], [$unassign, 'The role was already taken back.']] as [$action, $toast]) {
            $this->browser->submit($action);
            self::assertResponseRedirects(self::MEMBERS, Response::HTTP_SEE_OTHER);
            self::assertSame([['error', $toast]], FlashToasts::typesAndTitles($this->browser->followRedirect()));
        }
    }

    public function testARoleThatWasTakenBackMeanwhileStaysOnThePageOfTheMember(): void
    {
        StubRoleApi::assign(StubRoleApi::ROLE_ID, StubGroupApi::SAM);
        $unassign = $this->get(self::SAM)->filter('form[data-test="unassign-role"]')->form();
        StubRoleApi::forget(StubGroupApi::SAM);

        $this->browser->submit($unassign);

        self::assertResponseRedirects(self::SAM, Response::HTTP_SEE_OTHER);
        self::assertSame([['error', 'The role was already taken back.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testAUserWhoIsNoMemberIsTheNotFoundPage(): void
    {
        $unknown = self::MEMBERS . '/11111111-93d6-5e08-b1a7-2f6d8c0e4b39';
        foreach ([$unknown, $unknown . '/roles/assign', self::MEMBERS . '/sam'] as $url) {
            $this->get($url);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $url);
        }
    }

    public function testAUserWhoMayNotSeeTheMembersSeesNoEntryAndTheAccessDeniedPage(): void
    {
        StubIdentityApi::permissions(['can_view_tenant', 'can_view_audit_log']);

        self::assertCount(0, $this->get(self::TENANT)->filter(sprintf('a[href="%s"]', self::MEMBERS)));
        foreach ([self::MEMBERS, self::SAM] as $url) {
            $this->get($url);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, $url);
        }
    }

    private function get(string $path): Crawler
    {
        return $this->browser->request('GET', self::APP . $path);
    }
}
