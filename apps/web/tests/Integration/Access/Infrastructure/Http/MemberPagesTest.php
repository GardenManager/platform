<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Access\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Access\Application\View\MemberAccess;
use GardenManager\Web\Access\Infrastructure\Form\MemberSearchType;
use GardenManager\Web\Access\Infrastructure\Http\AssignRoleController;
use GardenManager\Web\Access\Infrastructure\Http\MemberController;
use GardenManager\Web\Access\Infrastructure\Http\MemberPages;
use GardenManager\Web\Access\Infrastructure\Http\MemberRoleCandidatesController;
use GardenManager\Web\Access\Infrastructure\Http\MembersController;
use GardenManager\Web\Access\Infrastructure\Http\RemoveMemberController;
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
 * come from, the choice of a role for the member, the search and the removal from the tenant.
 */
#[CoversClass(MembersController::class)]
#[CoversClass(MemberController::class)]
#[CoversClass(RemoveMemberController::class)]
#[CoversClass(MemberSearchType::class)]
#[CoversClass(MemberAccess::class)]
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

    /** The principal id of the signed-in user. */
    private const string ALICE = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        StubOidcProvider::start('3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77', 'Alice Example');
        StubIdentityApi::start(self::ALICE, 'Alice Example');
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
        self::assertSame([['Members', 'page'], ['Invitations', null], ['Groups', null], ['Roles', null]], $page->filter('[data-test="access-tabs"] a')->each(static fn(Crawler $tab): array => [$tab->text(), $tab->attr('aria-current')]));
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
            'userId' => StubGroupApi::SAM, 'displayName' => null, 'email' => null, 'role' => 'owner', 'groups' => [], 'roles' => [],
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
        self::assertSame(['Members', 'Invitations'], $this->get(self::MEMBERS)->filter('[data-test="access-tabs"] a')->each(static fn(Crawler $tab): string => $tab->text()));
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

        foreach ([[$assign, 'The membership in the tenant has already ended.'], [$unassign, 'The role was already taken back.']] as [$action, $toast]) {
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

    public function testTheDialogNamesWhatGoesWithTheMembershipAndRemovesTheMember(): void
    {
        StubGroupApi::join(StubGroupApi::SAM);
        StubRoleApi::assign(StubRoleApi::ROLE_ID, StubGroupApi::SAM, StubGroupApi::GROUP_ID);
        StubRoleApi::assign(StubRoleApi::AUDITOR, StubGroupApi::SAM);

        $dialog = $this->get(self::SAM)->filter('[data-test="remove-dialog"]');

        self::assertSame('Remove Sam Moss from North plots?', $dialog->filter('[data-slot="dialog-title"]')->text());
        self::assertStringStartsWith('Sam Moss loses access to the tenant at once', $dialog->filter('[data-slot="dialog-description"]')->text());
        self::assertSame(['Auditor', 'Greeters'], $dialog->filter('[data-test="lost-roles"] li')->each(static fn(Crawler $role): string => $role->text()), 'A role held twice is named once.');
        self::assertSame(['Pruners'], $dialog->filter('[data-test="lost-groups"] li')->each(static fn(Crawler $group): string => $group->text()));

        $this->browser->submit($dialog->filter('form[data-test="remove-form"]')->form());

        self::assertResponseRedirects(self::MEMBERS, Response::HTTP_SEE_OTHER);
        self::assertSame([StubGroupApi::KIM, StubGroupApi::LEE], StubGroupApi::tenantMembers());
        $page = $this->browser->followRedirect();
        self::assertSame([['success', 'The member no longer belongs to the tenant.']], FlashToasts::typesAndTitles($page));
        self::assertStringNotContainsString('Sam Moss', $page->filter('tbody')->text());
    }

    public function testTheDialogNamesTheFirstTenGroupsAndHowManyMoreThereAre(): void
    {
        StubIdentityApi::answer('GET', $this->api(StubGroupApi::SAM), StubGroupApi::json([
            'userId' => StubGroupApi::SAM, 'displayName' => 'Sam Moss', 'email' => null, 'role' => 'member', 'roles' => [], 'permissions' => [],
            'groups' => array_map(static fn(int $number): array => ['id' => sprintf('01JF3Q7X8Y9Z0A1B2C3D4E5G%02d', $number), 'name' => 'Group ' . $number], range(1, 12)),
        ]));

        $dialog = $this->get(self::SAM)->filter('[data-test="remove-dialog"]');

        self::assertSame([...array_map(static fn(int $number): string => 'Group ' . $number, range(1, 10)), 'and 2 more'], $dialog->filter('[data-test="lost-groups"] li')->each(static fn(Crawler $group): string => $group->text()));
        self::assertCount(0, $dialog->filter('[data-test="lost-roles"]'));
    }

    public function testTheOwnPageLeadsToTheSettingsToLeaveTheTenant(): void
    {
        StubGroupApi::joinTenant(self::ALICE, 'Alice Example');
        foreach ([StubIdentityApi::EVERY_PERMISSION, ['can_view_tenant', 'can_view_members', 'can_manage_roles']] as $permissions) {
            StubIdentityApi::permissions($permissions);
            $page = $this->get(self::MEMBERS . '/' . self::ALICE);

            self::assertSame(['Leave the tenant', self::TENANT . '/settings#membership'], [$page->filter('[data-test="leave-link"]')->text(), $page->filter('[data-test="leave-link"]')->attr('href')]);
            self::assertCount(0, $page->filter('[data-test="remove-member"], [data-test="remove-dialog"]'));
        }
        self::assertCount(0, $this->get(self::SAM)->filter('[data-test="leave-link"]'));
        self::assertCount(1, $this->get(self::TENANT . '/settings')->filter('#membership'));
    }

    public function testTheDialogSaysThatAnAdminOfTheOrganizationKeepsTheTenant(): void
    {
        StubIdentityApi::answer('GET', $this->api(StubGroupApi::SAM), StubGroupApi::json([
            'userId' => StubGroupApi::SAM, 'displayName' => 'Sam Moss', 'email' => null, 'role' => 'member', 'groups' => [], 'roles' => [],
            'permissions' => [['permission' => 'can_view_tenant', 'sources' => [['type' => 'member', 'role' => null, 'group' => null], ['type' => 'organization-admin', 'role' => null, 'group' => null]]]],
        ]));

        self::assertSame(
            'The membership goes, but Sam Moss is an admin of the organization and can still open and manage the tenant. An open invitation for their email address is revoked.',
            $this->get(self::SAM)->filter('[data-test="remove-dialog"] [data-slot="dialog-description"]')->text(),
        );
    }

    public function testARefusedRemovalIsAToastOnThePageOfTheMemberOrOnTheMembersOnceTheyAreGone(): void
    {
        StubGroupApi::lastOwner(StubGroupApi::SAM);
        $remove = $this->get(self::SAM)->filter('form[data-test="remove-form"]')->form();
        $url = $this->api(StubGroupApi::SAM);

        $this->browser->submit($remove);
        self::assertResponseRedirects(self::SAM, Response::HTTP_SEE_OTHER);
        self::assertSame([['error', 'This is the last owner of the tenant. Make someone else an owner first.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));

        StubIdentityApi::answer('DELETE', $url, StubGroupApi::problem(403, 'owner-removal-not-allowed'));
        $this->browser->submit($remove);
        self::assertResponseRedirects(self::SAM, Response::HTTP_SEE_OTHER);
        self::assertSame([['error', 'Only another owner or an admin of the organization can remove an owner.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));

        StubIdentityApi::answer('DELETE', $url, StubGroupApi::problem(404, 'membership-not-found'));
        StubGroupApi::leaveTenant(StubGroupApi::SAM);
        $this->browser->submit($remove);
        self::assertResponseRedirects(self::MEMBERS, Response::HTTP_SEE_OTHER);
        self::assertSame([['error', 'The membership in the tenant has already ended.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testTheRemovalShowsOnlyToWhoMayRemoveTheMember(): void
    {
        StubGroupApi::lastOwner(StubGroupApi::KIM);
        $offered = fn(string $user): int => $this->get(self::MEMBERS . '/' . $user)->filter('[data-test="remove-member"]')->count();
        self::assertSame([1, 1], [$offered(StubGroupApi::SAM), $offered(StubGroupApi::KIM)]);

        StubIdentityApi::permissions(['can_view_tenant', 'can_view_members', 'can_manage_members']);
        self::assertSame([1, 0], [$offered(StubGroupApi::SAM), $offered(StubGroupApi::KIM)], 'A role removes no owner.');

        StubIdentityApi::permissions(['can_view_tenant', 'can_view_members', 'can_manage_roles']);
        self::assertSame(0, $offered(StubGroupApi::SAM));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Sam Moss', $this->get(self::SAM)->filter('main h1')->text(), 'Who manages the roles only sees the member, whose groups identity keeps back.');
    }

    public function testTheSearchListsTheMembersItFindsAndTheTableKeepsIt(): void
    {
        $page = $this->get(self::MEMBERS);
        self::assertCount(0, $page->filter('[data-test="search-clear"]'));

        $page = $this->browser->submit($page->filter('form[data-test="member-search"]')->form(['search' => ' SAM ']));

        self::assertResponseIsSuccessful();
        self::assertSame(['Sam Moss'], $page->filter('[data-test="member-link"]')->each(static fn(Crawler $name): string => $name->text()));
        self::assertSame('SAM', $page->filter('input[name="search"]')->attr('value'));
        self::assertSame(self::MEMBERS, $page->filter('[data-test="search-clear"]')->attr('href'));
        self::assertCount(1, array_filter(array_column(StubIdentityApi::requests(), 'url'), static fn(string $url): bool => str_ends_with($url, '/members?search=SAM')), 'The table renders the page that the controller read.');

        $page = $this->get(self::MEMBERS . '?search=example.com');
        self::assertCount(2, $page->filter('[data-test="member-link"]'));
        self::assertStringContainsString('No member found', $this->get(self::MEMBERS . '?search=nobody')->filter('main')->text());
        $this->get(self::MEMBERS . '?search=example.com&cursor=page-9');
        self::assertResponseRedirects(self::MEMBERS . '?search=example.com', Response::HTTP_SEE_OTHER);
        self::assertStringNotContainsString('nobody', CapturedLog::output(), 'No log line holds what was searched for.');
    }

    public function testASearchThatIdentityRefusesShowsAtItsFieldWithoutATable(): void
    {
        $page = $this->get(self::MEMBERS . '?search=a%01b');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('The search has a control character.', $page->filter('#search_error')->text());
        self::assertCount(0, $page->filter('[data-test="members"]'));
        self::assertCount(1, $page->filter('[data-test="members-failed"]'));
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

    private function api(string $user): string
    {
        return sprintf('%sv1/tenants/%s/members/%s', StubIdentityApi::BASE_URI, StubIdentityApi::TENANT_ID, $user);
    }

    private function get(string $path): Crawler
    {
        return $this->browser->request('GET', self::APP . $path);
    }
}
