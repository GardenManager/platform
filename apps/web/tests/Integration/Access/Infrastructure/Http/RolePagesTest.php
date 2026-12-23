<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Access\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Access\Infrastructure\Form\ConfirmedDeletionType;
use GardenManager\Web\Access\Infrastructure\Form\RoleType;
use GardenManager\Web\Access\Infrastructure\Http\AccessPages;
use GardenManager\Web\Access\Infrastructure\Http\AssigneeOfRoute;
use GardenManager\Web\Access\Infrastructure\Http\AssignRoleController;
use GardenManager\Web\Access\Infrastructure\Http\CreateRoleController;
use GardenManager\Web\Access\Infrastructure\Http\DeleteRoleController;
use GardenManager\Web\Access\Infrastructure\Http\EditRoleController;
use GardenManager\Web\Access\Infrastructure\Http\RoleController;
use GardenManager\Web\Access\Infrastructure\Http\RoleGroupCandidatesController;
use GardenManager\Web\Access\Infrastructure\Http\RoleMemberCandidatesController;
use GardenManager\Web\Access\Infrastructure\Http\RolePages;
use GardenManager\Web\Access\Infrastructure\Http\RolesController;
use GardenManager\Web\Access\Infrastructure\Http\UnassignRoleController;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessTexts;
use GardenManager\Web\Access\Infrastructure\Table\RoleAssigneesTable;
use GardenManager\Web\Access\Infrastructure\Table\RoleGroupCandidatesTable;
use GardenManager\Web\Access\Infrastructure\Table\RoleMemberCandidatesTable;
use GardenManager\Web\Access\Infrastructure\Table\RolesTable;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubGroupApi;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\StubRoleApi;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * The pages of the roles of a tenant over StubRoleApi: the list, a role with those it is assigned to, its forms and the
 * choice of a member or a group.
 */
#[CoversClass(RolesController::class)]
#[CoversClass(RoleController::class)]
#[CoversClass(CreateRoleController::class)]
#[CoversClass(EditRoleController::class)]
#[CoversClass(DeleteRoleController::class)]
#[CoversClass(RoleMemberCandidatesController::class)]
#[CoversClass(RoleGroupCandidatesController::class)]
#[CoversClass(AssignRoleController::class)]
#[CoversClass(UnassignRoleController::class)]
#[CoversClass(AssigneeOfRoute::class)]
#[CoversClass(RolePages::class)]
#[CoversClass(AccessPages::class)]
#[CoversClass(RoleType::class)]
#[CoversClass(ConfirmedDeletionType::class)]
#[CoversClass(RolesTable::class)]
#[CoversClass(RoleAssigneesTable::class)]
#[CoversClass(RoleMemberCandidatesTable::class)]
#[CoversClass(RoleGroupCandidatesTable::class)]
#[CoversClass(AccessTexts::class)]
final class RolePagesTest extends WebTestCase
{
    use SignsIn;

    private const string TENANT = '/t/' . StubIdentityApi::TENANT_ID;
    private const string ROLES = self::TENANT . '/roles';
    private const string ROLE = self::ROLES . '/' . StubRoleApi::ROLE_ID;
    private const string UNKNOWN = self::ROLES . '/01JF3Q7X8Y9Z0A1B2C3D4E5RZZ';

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

    public function testTheListShowsTheRolesByTheirNamesWithTheNamesOfTheirPermissions(): void
    {
        $page = $this->get(self::ROLES);

        self::assertResponseIsSuccessful();
        self::assertSame('Roles', $page->filter('main h1')->text());
        self::assertSame([
            ['Administrator Default', 'Manage members Manage groups Manage roles See the audit log'],
            ['Auditor Default', 'See the audit log'],
        ], self::rows($page));
        self::assertSame([['Greeters', 'Manage members']], self::rows($this->get(self::ROLES . '?cursor=page-1')));
        self::assertSame(self::ROLES . '/' . StubRoleApi::ADMINISTRATOR, $page->filter('[data-test="role-link"]')->first()->attr('href'));
        self::assertSame([['North plots', self::TENANT], ['Roles', null]], self::breadcrumbs($page));
        self::assertSame(['Roles'], $page->filter('[data-test="access-tabs"] a[aria-current="page"]')->each(static fn(Crawler $tab): string => $tab->text()));
        $this->get(self::ROLES . '?cursor=page-7');
        self::assertResponseRedirects(self::ROLES, Response::HTTP_SEE_OTHER);
    }

    public function testCreatesARoleWithTheCheckedPermissionsAndShowsIt(): void
    {
        $page = $this->get(self::ROLES . '/new');
        self::assertResponseIsSuccessful();
        self::assertSame(['Manage members', 'Manage groups', 'Manage roles', 'See the audit log'], $page->filter('fieldset label')->each(static fn(Crawler $label): string => $label->text()));
        self::assertStringContainsString('give themselves every permission a role can hold', $page->filter('#role_can_manage_roles_help')->text());
        $form = $page->filter('form[data-test="role-form"]')->form();
        $form->setValues(['role[name]' => 'Readers', 'role[can_view_audit_log]' => true, 'role[can_manage_groups]' => true]);

        $this->browser->submit($form);

        self::assertResponseRedirects(self::ROLES . '/' . StubRoleApi::CREATED_ROLE_ID, Response::HTTP_SEE_OTHER);
        self::assertSame(['name' => 'Readers', 'permissions' => ['can_manage_groups', 'can_view_audit_log']], StubRoleApi::role(StubRoleApi::CREATED_ROLE_ID));
        self::assertSame([$page->filter('input#role_idempotencyKey')->attr('value')], StubIdentityApi::lastRequest()['headers']['idempotency-key'] ?? null);
        $page = $this->browser->followRedirect();
        self::assertSame([['success', 'The role was created.']], FlashToasts::typesAndTitles($page));
        self::assertSame(['Readers', '0 members, 0 groups'], [$page->filter('main h1')->text(), $page->filter('[data-test="assignee-count"]')->text()]);
        self::assertSame(['Manage groups', 'See the audit log'], $page->filter('[data-test="role-permission"]')->each(static fn(Crawler $permission): string => $permission->text()));
        self::assertStringContainsString('Assigned to nobody yet', $page->filter('[data-test="empty-state"]')->text());
    }

    public function testATakenNameShowsAtTheFormWithTheEnteredValues(): void
    {
        $form = $this->get(self::ROLES . '/new')->filter('form[data-test="role-form"]')->form();
        $form->setValues(['role[name]' => 'Greeters', 'role[can_manage_roles]' => true]);

        $page = $this->browser->submit($form);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('Another role already has this name.', $page->filter('[data-test="form-errors"]')->text());
        self::assertSame(['role_can_manage_roles'], $page->filter('fieldset input[checked]')->each(static fn(Crawler $box): ?string => $box->attr('id')));
    }

    public function testARoleThatSomeoneElseChangedMeanwhileShowsWhatIsSavedAtEachFieldThatDiffers(): void
    {
        $page = $this->get(self::ROLE . '/edit');
        self::assertSame(['Greeters', ['role_can_manage_members']], [$page->filter('#role_name')->attr('value'), $page->filter('fieldset input[checked]')->each(static fn(Crawler $box): ?string => $box->attr('id'))]);
        $form = $page->filter('form[data-test="role-form"]')->form();
        StubRoleApi::add(StubRoleApi::ROLE_ID, 'Greeters', ['can_manage_roles']);
        $form->setValues(['role[can_view_audit_log]' => true]);

        $page = $this->browser->submit($form);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['name' => 'Greeters', 'permissions' => ['can_manage_roles']], StubRoleApi::role());
        self::assertSame(
            [['role_can_manage_members_saved', 'Saved value: Not selected'], ['role_can_manage_roles_saved', 'Saved value: Selected'], ['role_can_view_audit_log_saved', 'Saved value: Not selected']],
            $page->filter('[data-test="saved-value"]')->each(static fn(Crawler $saved): array => [$saved->attr('id'), $saved->text()]),
        );

        $this->browser->submit($page->filter('form[data-test="role-form"]')->form());
        self::assertResponseRedirects(self::ROLE, Response::HTTP_SEE_OTHER);
        self::assertSame(['name' => 'Greeters', 'permissions' => ['can_manage_members', 'can_view_audit_log']], StubRoleApi::role());
        self::assertSame([['success', 'The role was saved.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testADefaultRoleIsShownAndAssignedAndNeitherChangedNorDeleted(): void
    {
        $page = $this->get(self::ROLES . '/' . StubRoleApi::AUDITOR);

        self::assertSame(['Auditor', 'Every tenant has this role. It can be assigned, but neither changed nor deleted.'], [$page->filter('main h1')->text(), $page->filter('[data-test="role-locked"]')->text()]);
        self::assertCount(0, $page->filter('[data-test="edit-role"], [data-test="delete-role"], [data-test="delete-dialog"]'));
        self::assertCount(2, $page->filter('[data-test="assign-members"], [data-test="assign-groups"]'));
        $this->get(self::ROLES . '/' . StubRoleApi::AUDITOR . '/edit');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testARoleIsAssignedToMembersAndGroupsListedAndTakenBack(): void
    {
        $page = $this->get(self::ROLE . '/members/assign');
        self::assertStringContainsString('Choose who gets the role Greeters.', $page->filter('main')->text());
        self::assertSame([['Sam Moss', 'sam@example.com', 'Assign Sam Moss'], ['kim@example.com', 'kim@example.com', 'Assign kim@example.com']], self::rows($page));
        $this->browser->submit($page->filter(sprintf('form[data-id="%s"]', StubGroupApi::SAM))->form());
        self::assertResponseRedirects(self::ROLE . '/members/assign', Response::HTTP_SEE_OTHER);
        $page = $this->browser->followRedirect();
        self::assertSame([['success', 'The role is assigned.']], FlashToasts::typesAndTitles($page));
        self::assertCount(0, $page->filter(sprintf('form[data-id="%s"]', StubGroupApi::SAM)));

        $page = $this->get(self::ROLE . '/groups/assign');
        self::assertSame([['Pruners', '0', 'Assign Pruners']], self::rows($page));
        $this->browser->submit($page->filter('form[data-test="assign-role"]')->form());
        self::assertResponseRedirects(self::ROLE . '/groups/assign', Response::HTTP_SEE_OTHER);
        self::assertStringContainsString('There is no other group', $this->browser->followRedirect()->filter('[data-test="empty-state"]')->text());

        $page = $this->get(self::ROLE);
        self::assertSame('1 member, 1 group', $page->filter('[data-test="assignee-count"]')->text());
        self::assertSame([['Sam Moss', 'sam@example.com', 'Member', 'Remove Sam Moss'], ['Pruners', '', 'Group', 'Remove Pruners']], self::rows($page));
        foreach ([StubGroupApi::SAM, StubGroupApi::GROUP_ID] as $assignee) {
            $this->browser->submit($this->get(self::ROLE)->filter(sprintf('form[data-id="%s"]', $assignee))->form());
            self::assertResponseRedirects(self::ROLE, Response::HTTP_SEE_OTHER);
            self::assertSame([['success', 'The role is no longer assigned.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
        }
        self::assertSame([], StubRoleApi::assigneesOf());
    }

    public function testAnAssignmentReturnsToItsPageOfTheListAndToTheFirstPastTheLast(): void
    {
        $page = $this->get(self::ROLE . '/members/assign?cursor=page-1');
        self::assertSame([[StubGroupApi::LEE, '', 'Assign ' . StubGroupApi::LEE]], self::rows($page));

        $this->browser->submit($page->filter('form[data-test="assign-role"]')->form());

        self::assertResponseRedirects(self::ROLE . '/members/assign?cursor=page-1', Response::HTTP_SEE_OTHER);
        $this->browser->followRedirect();
        self::assertResponseRedirects(self::ROLE . '/members/assign', Response::HTTP_SEE_OTHER);
        foreach (['/groups/assign', ''] as $list) {
            $this->get(self::ROLE . $list . '?cursor=page-3');
            self::assertResponseRedirects(self::ROLE . $list, Response::HTTP_SEE_OTHER);
        }
    }

    public function testWhatChangedMeanwhileIsAToastOnThePageThatShowsWhatIsLeft(): void
    {
        StubRoleApi::assign(StubRoleApi::ROLE_ID, StubGroupApi::KIM);
        $assign = $this->get(self::ROLE . '/members/assign')->filter(sprintf('form[data-id="%s"]', StubGroupApi::SAM))->form();
        $unassign = $this->get(self::ROLE)->filter('form[data-test="unassign-role"]')->form();
        StubGroupApi::leaveTenant(StubGroupApi::SAM);
        StubRoleApi::forget(StubGroupApi::KIM);

        $this->browser->submit($assign);
        self::assertSame([['error', 'The membership in the tenant has already ended.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
        $this->browser->submit($unassign);
        self::assertResponseRedirects(self::ROLE, Response::HTTP_SEE_OTHER);
        self::assertSame([['error', 'The role was already taken back.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));

        StubIdentityApi::answer('PUT', sprintf('%sv1/tenants/%s/roles/%s/members/%s', StubIdentityApi::BASE_URI, StubIdentityApi::TENANT_ID, StubRoleApi::ROLE_ID, StubGroupApi::KIM), StubIdentityApi::problem(409, ['type' => 'role-full', 'title' => 'Role full', 'status' => 409]));
        $this->browser->submit($this->get(self::ROLE . '/members/assign')->filter(sprintf('form[data-id="%s"]', StubGroupApi::KIM))->form());
        self::assertSame([['error', 'The role is assigned to as many members and groups as it can be. Take it from one of them first, or add members to a group that has it.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testTheDialogNamesWhoAndWhatUsesTheRoleAndItsConfirmationDeletesIt(): void
    {
        StubRoleApi::assign(StubRoleApi::ROLE_ID, StubGroupApi::SAM, StubGroupApi::GROUP_ID, StubGroupApi::KIM);
        $page = $this->get(self::ROLE . '?cursor=page-1');
        $dialog = $page->filter('dialog[data-test="delete-dialog"]');
        self::assertStringContainsString('Delete Greeters?', $dialog->text());
        self::assertStringContainsString('who lose what it allows unless they have it another way', $dialog->text());
        self::assertSame(['Sam Moss', 'Group Pruners', 'and 1 more'], $dialog->filter('[data-test="goes-along"] li')->each(static fn(Crawler $name): string => $name->text()));

        $this->browser->submit($page->filter('form[data-test="delete-form"]')->form());

        self::assertResponseRedirects(self::ROLES, Response::HTTP_SEE_OTHER);
        self::assertNull(StubRoleApi::role());
        self::assertSame([['success', 'The role was deleted.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testARoleThatWasAssignedSinceTheDialogWasShownStays(): void
    {
        $page = $this->get(self::ROLE);
        self::assertStringContainsString('The role is assigned to nobody.', $page->filter('dialog[data-test="delete-dialog"]')->text());
        StubRoleApi::assign(StubRoleApi::ROLE_ID, StubGroupApi::SAM);

        $this->browser->submit($page->filter('form[data-test="delete-form"]')->form());

        self::assertResponseRedirects(self::ROLE, Response::HTTP_SEE_OTHER);
        self::assertSame([['error', 'The role is assigned to someone now. Check who has it, then delete the role again.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
        self::assertNotNull(StubRoleApi::role());
    }

    /**
     * @param list<string> $left the permissions that the user keeps
     */
    #[TestWith([['can_view_tenant', 'can_view_members', 'can_manage_members'], '/members'])]
    #[TestWith([['can_view_tenant'], ''])]
    public function testWhoTakesTheirOwnPermissionAwayLandsWhereTheyStillMayBe(array $left, string $lands): void
    {
        StubRoleApi::assign(StubRoleApi::ROLE_ID, StubGroupApi::SAM);
        $unassign = $this->get(self::ROLE)->filter('form[data-test="unassign-role"]')->form();
        StubIdentityApi::answer('GET', StubIdentityApi::myPermissions(StubIdentityApi::TENANT_ID), StubGroupApi::json(['permissions' => $left]));

        $this->browser->submit($unassign);

        self::assertResponseRedirects(self::TENANT . $lands, Response::HTTP_SEE_OTHER);
        self::assertSame([], StubRoleApi::assigneesOf());
    }

    #[TestWith(['/members/' . StubGroupApi::SAM . '/assign'])]
    #[TestWith(['/groups/' . StubGroupApi::GROUP_ID . '/assign'])]
    #[TestWith(['/members/' . StubGroupApi::KIM . '/unassign'])]
    #[TestWith(['/delete'])]
    public function testAnActionFromAnotherOriginIsRefused(string $action): void
    {
        StubRoleApi::assign(StubRoleApi::ROLE_ID, StubGroupApi::KIM);

        $this->browser->request('POST', self::APP . self::ROLE . $action, ['delete_role' => ['confirmed' => 'yes']], server: ['HTTP_ORIGIN' => 'https://elsewhere.example', 'HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertSame([StubGroupApi::KIM], StubRoleApi::assigneesOf());
        self::assertSame([['error', 'This could not be done. Reload the page and try again.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    #[TestWith([''])]
    #[TestWith(['/edit'])]
    #[TestWith(['/members/assign'])]
    #[TestWith(['/groups/assign'])]
    public function testAnUnknownRoleIsTheNotFoundPageWithItsText(string $page): void
    {
        $shown = $this->get(self::UNKNOWN . $page);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertStringContainsString('This role does not exist or was deleted.', $shown->filter('main')->text());
    }

    public function testAUserWhoMayNotManageTheRolesSeesNoTabAndTheAccessDeniedPage(): void
    {
        StubIdentityApi::permissions(['can_view_tenant', 'can_view_members', 'can_manage_members', 'can_manage_groups', 'can_manage_tenant', 'can_view_audit_log']);

        self::assertCount(0, $this->get(self::TENANT . '/members')->filter(sprintf('a[href="%s"]', self::ROLES)));
        foreach (['', '/new', '/' . StubRoleApi::ROLE_ID, '/' . StubRoleApi::ROLE_ID . '/edit', '/' . StubRoleApi::ROLE_ID . '/members/assign', '/' . StubRoleApi::ROLE_ID . '/groups/assign'] as $path) {
            $page = $this->get(self::ROLES . $path);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, $path);
            self::assertCount(0, $page->filter('[data-test="create-role"], [data-test="role-form"], [data-test="assign-role"], [data-test="unassign-role"], [data-test="delete-role"]'), $path);
        }
    }

    private function get(string $path): Crawler
    {
        return $this->browser->request('GET', self::APP . $path);
    }

    /**
     * @return array<array-key, mixed> the texts of the cells of each row
     */
    private static function rows(Crawler $page): array
    {
        return $page->filter('tbody tr')->each(static fn(Crawler $row): array => $row->filter('td')->each(static fn(Crawler $cell): string => $cell->text()));
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function breadcrumbs(Crawler $page): array
    {
        return $page->filter('[data-test="breadcrumbs"] li[data-slot="breadcrumb-item"]')->each(static fn(Crawler $item): array => [trim($item->text()), $item->filter('a')->count() > 0 ? $item->filter('a')->attr('href') : null]);
    }
}
