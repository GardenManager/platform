<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Access\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Problem\ConstraintCode;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Access\Infrastructure\Form\ConfirmedDeletionType;
use GardenManager\Web\Access\Infrastructure\Form\GroupType;
use GardenManager\Web\Access\Infrastructure\Http\AccessAction;
use GardenManager\Web\Access\Infrastructure\Http\AddGroupMemberController;
use GardenManager\Web\Access\Infrastructure\Http\CreateGroupController;
use GardenManager\Web\Access\Infrastructure\Http\DeleteGroupController;
use GardenManager\Web\Access\Infrastructure\Http\EditGroupController;
use GardenManager\Web\Access\Infrastructure\Http\GroupCandidatesController;
use GardenManager\Web\Access\Infrastructure\Http\GroupController;
use GardenManager\Web\Access\Infrastructure\Http\GroupPages;
use GardenManager\Web\Access\Infrastructure\Http\GroupsController;
use GardenManager\Web\Access\Infrastructure\Http\RemoveGroupMemberController;
use GardenManager\Web\Access\Infrastructure\Navigation\AccessNavigation;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessProblemTypes;
use GardenManager\Web\Access\Infrastructure\Table\GroupCandidatesTable;
use GardenManager\Web\Access\Infrastructure\Table\GroupMembersTable;
use GardenManager\Web\Access\Infrastructure\Table\GroupsTable;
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
 * The pages of the groups of a tenant over StubGroupApi: the list, a group with its members, its forms and the choice
 * of a member of the tenant.
 */
#[CoversClass(GroupsController::class)]
#[CoversClass(GroupController::class)]
#[CoversClass(CreateGroupController::class)]
#[CoversClass(EditGroupController::class)]
#[CoversClass(DeleteGroupController::class)]
#[CoversClass(GroupCandidatesController::class)]
#[CoversClass(AddGroupMemberController::class)]
#[CoversClass(RemoveGroupMemberController::class)]
#[CoversClass(GroupPages::class)]
#[CoversClass(AccessAction::class)]
#[CoversClass(GroupType::class)]
#[CoversClass(ConfirmedDeletionType::class)]
#[CoversClass(AccessNavigation::class)]
#[CoversClass(AccessProblemTypes::class)]
#[CoversClass(GroupsTable::class)]
#[CoversClass(GroupMembersTable::class)]
#[CoversClass(GroupCandidatesTable::class)]
final class GroupPagesTest extends WebTestCase
{
    use SignsIn;

    private const string TENANT = '/t/' . StubIdentityApi::TENANT_ID;
    private const string GROUPS = self::TENANT . '/groups';
    private const string GROUP = self::GROUPS . '/' . StubGroupApi::GROUP_ID;
    private const string CANDIDATES = self::GROUP . '/members/add';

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

    public function testTheListShowsTheGroupsWithTheirDescriptionAndTheNumberOfTheirMembers(): void
    {
        StubGroupApi::join(StubGroupApi::SAM, StubGroupApi::KIM);
        StubGroupApi::add('01JF3Q7X8Y9Z0A1B2C3D4E5G3C', '<b>Waterers</b>');

        $page = $this->get(self::GROUPS);

        self::assertResponseIsSuccessful();
        self::assertSame('Groups', $page->filter('main h1')->text());
        self::assertSame([['Pruners', self::GROUP], ['<b>Waterers</b>', self::GROUPS . '/01JF3Q7X8Y9Z0A1B2C3D4E5G3C']], $page->filter('[data-test="group-link"]')->each(static fn(Crawler $link): array => [$link->text(), $link->attr('href')]));
        self::assertSame(['2', '0'], $page->filter('[data-test="group-member-count"]')->each(static fn(Crawler $count): string => $count->text()));
        self::assertSame(['Prune the orchard. In winter.', ''], $page->filter('[data-test="group-description"]')->each(static fn(Crawler $text): string => $text->text()));
        self::assertSame([['North plots', '/t/' . StubIdentityApi::TENANT_ID], ['Groups', null]], self::breadcrumbs($page));
        self::assertSame(['Access'], $page->filter('[data-test="navigation"] a[aria-current="true"]')->each(static fn(Crawler $link): string => $link->text()));
        self::assertSame([['Members', self::TENANT . '/members', null], ['Invitations', self::TENANT . '/invitations', null], ['Groups', self::GROUPS, 'page'], ['Roles', self::TENANT . '/roles', null]], $page->filter('[data-test="access-tabs"] a')->each(static fn(Crawler $tab): array => [$tab->text(), $tab->attr('href'), $tab->attr('aria-current')]));
        self::assertCount(1, $page->filter(sprintf('a[data-test="create-group"][href="%s/new"]', self::GROUPS)));
    }

    public function testATenantWithoutGroupsShowsTheEmptyState(): void
    {
        $this->submitDeletion($this->get(self::GROUP));
        $page = $this->browser->followRedirect();

        self::assertSame([['success', 'The group was deleted.']], FlashToasts::typesAndTitles($page));
        self::assertStringContainsString('No groups yet', $page->filter('[data-test="empty-state"]')->text());
        self::assertSame([], StubGroupApi::groups());
    }

    public function testCreatesAGroupAndShowsIt(): void
    {
        $page = $this->get(self::GROUPS . '/new');
        self::assertResponseIsSuccessful();
        self::assertSame([['North plots', '/t/' . StubIdentityApi::TENANT_ID], ['Groups', self::GROUPS], ['New group', null]], self::breadcrumbs($page));
        self::assertSame(['Access'], $page->filter('[data-test="navigation"] a[aria-current="true"]')->each(static fn(Crawler $link): string => $link->text()));

        $this->browser->submit($page->filter('form[data-test="group-form"]')->form(), ['group[name]' => 'Waterers', 'group[description]' => 'In summer.']);

        self::assertResponseRedirects(self::GROUPS . '/' . StubGroupApi::CREATED_GROUP_ID, Response::HTTP_SEE_OTHER);
        self::assertSame(['name' => 'Waterers', 'description' => 'In summer.'], json_decode(StubIdentityApi::lastRequest()['body'], true));
        self::assertSame([$page->filter('input#group_idempotencyKey')->attr('value')], StubIdentityApi::lastRequest()['headers']['idempotency-key'] ?? null);
        $page = $this->browser->followRedirect();
        self::assertSame([['success', 'The group was created.']], FlashToasts::typesAndTitles($page));
        self::assertSame(['Waterers', 'In summer.', 'No members'], [$page->filter('main h1')->text(), $page->filter('[data-test="group-description"]')->text(), $page->filter('[data-test="member-count"]')->text()]);
        self::assertStringContainsString('No members yet', $page->filter('[data-test="empty-state"]')->text());
    }

    public function testANameThatIsTakenAndAViolationShowAtTheFormWithTheEnteredValues(): void
    {
        $page = $this->browser->submit($this->get(self::GROUPS . '/new')->filter('form[data-test="group-form"]')->form(), ['group[name]' => 'Pruners', 'group[description]' => 'Kept.']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('Another group already has this name.', $page->filter('form[data-test="group-form"]')->text());
        self::assertSame('Kept.', $page->filter('#group_description')->text());
        self::assertStringNotContainsString('The detail of the API.', $page->text());

        StubIdentityApi::answer('PATCH', StubIdentityApi::BASE_URI . 'v1/tenants/' . StubIdentityApi::TENANT_ID . '/groups/' . StubGroupApi::GROUP_ID, StubIdentityApi::problem(422, ['type' => 'validation-failed', 'title' => 'Validation failed', 'status' => 422, 'violations' => [
            ['propertyPath' => 'description', 'code' => ConstraintCode::TooLong->value, 'message' => 'This value is too long.'],
        ]]));
        $page = $this->browser->submit($this->get(self::GROUP . '/edit')->filter('form[data-test="group-form"]')->form(), ['group[description]' => str_repeat('d', 1001)]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('This value is too long.', $page->filter('#group_description_error')->text());
    }

    public function testATakenNameKeepsTheFormWhileThePermissionsCannotBeRead(): void
    {
        $form = $this->get(self::GROUPS . '/new')->filter('form[data-test="group-form"]')->form();
        StubIdentityApi::answer('GET', StubIdentityApi::myPermissions(StubIdentityApi::TENANT_ID), StubIdentityApi::problem(503, ['type' => 'service-unavailable', 'title' => 'Service unavailable', 'status' => 503]));

        $page = $this->browser->submit($form, ['group[name]' => 'Pruners', 'group[description]' => 'Kept.']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('Another group already has this name.', $page->filter('form[data-test="group-form"]')->text());
        self::assertSame('Kept.', $page->filter('#group_description')->text());
    }

    public function testEditsTheNameAndTheDescription(): void
    {
        $page = $this->get(self::GROUP . '/edit');
        self::assertSame([['North plots', '/t/' . StubIdentityApi::TENANT_ID], ['Groups', self::GROUPS], ['Pruners', self::GROUP], ['Edit group', null]], self::breadcrumbs($page));
        self::assertSame('Pruners', $page->filter('#group_name')->attr('value'));

        $this->browser->submit($page->filter('form[data-test="group-form"]')->form(), ['group[name]' => 'Orchard', 'group[description]' => '']);

        self::assertResponseRedirects(self::GROUP, Response::HTTP_SEE_OTHER);
        self::assertSame(['application/merge-patch+json'], StubIdentityApi::lastRequest()['headers']['content-type'] ?? null);
        self::assertSame(['"1"'], StubIdentityApi::lastRequest()['headers']['if-match'] ?? null);
        $page = $this->browser->followRedirect();
        self::assertSame([['success', 'The group was saved.']], FlashToasts::typesAndTitles($page));
        self::assertSame(['Orchard', 'No description'], [$page->filter('main h1')->text(), $page->filter('[data-test="group-description"]')->text()]);
    }

    public function testAGroupThatSomeoneElseChangedMeanwhileKeepsTheirValuesUntilTheFormIsSentAgain(): void
    {
        $form = $this->get(self::GROUP . '/edit')->filter('form[data-test="group-form"]')->form();
        StubGroupApi::add(StubGroupApi::GROUP_ID, '<b>Orchard</b>', "Prune the orchard.\nIn winter.");

        $page = $this->browser->submit($form, ['group[name]' => 'Cutters', 'group[description]' => "Prune the orchard.\r\nIn winter."]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['<b>Orchard</b>'], array_column(StubGroupApi::groups(), 'name'));
        self::assertStringContainsString('Someone else changed this in the meantime.', $page->filter('[data-test="form-errors"]')->text());
        self::assertSame(['Cutters', 'Saved value: <b>Orchard</b>'], [$page->filter('#group_name')->attr('value'), $page->filter('#group_name_saved')->text()]);
        self::assertCount(1, $page->filter('[data-test="saved-value"]'), 'The description is the saved one.');

        StubGroupApi::add(StubGroupApi::GROUP_ID, 'Orchard', '');
        $page = $this->browser->submit($page->filter('form[data-test="group-form"]')->form());
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('The saved value is empty.', $page->filter('#group_description_saved')->text());

        $this->browser->submit($page->filter('form[data-test="group-form"]')->form());
        self::assertResponseRedirects(self::GROUP, Response::HTTP_SEE_OTHER);
        self::assertSame(['Cutters'], array_column(StubGroupApi::groups(), 'name'));
    }

    public function testAFormWithoutItsVersionChangesNothing(): void
    {
        $form = $this->get(self::GROUP . '/edit')->filter('form[data-test="group-form"]')->form();

        $this->browser->submit($form, ['group[name]' => 'Cutters', 'group[version]' => '']);

        self::assertSame(['Pruners'], array_column(StubGroupApi::groups(), 'name'));
    }

    public function testAGroupShowsItsMembersByWhatTellsThemApart(): void
    {
        StubGroupApi::join(StubGroupApi::SAM, StubGroupApi::KIM, StubGroupApi::LEE);

        $page = $this->get(self::GROUP);
        self::assertSame('3 members', $page->filter('[data-test="member-count"]')->text());
        self::assertSame([['Sam Moss', 'sam@example.com'], ['kim@example.com', 'kim@example.com']], self::people($page));
        self::assertSame(['Remove Sam Moss', 'Remove kim@example.com'], $page->filter('form[data-test="remove-member"] button')->each(static fn(Crawler $button): string => $button->text()));

        self::assertSame([[StubGroupApi::LEE, '']], self::people($this->get(self::GROUP . '?cursor=page-1')));
    }

    public function testAGroupTellsTheMembersOfTheGroupClaimFromThoseAddedByHand(): void
    {
        StubGroupApi::join(StubGroupApi::SAM);
        StubGroupApi::joinByClaim(StubGroupApi::KIM);

        $page = $this->get(self::GROUP);

        self::assertSame([
            ['manual', 'By hand'],
            ['claim', 'By the sign-in service Who is removed here comes back at the next sign-in while the sign-in service still names them.'],
        ], $page->filter('[data-test="member-origin"]')->each(static fn(Crawler $origin): array => [$origin->attr('data-origin'), $origin->text()]));
        self::assertSame(['Remove Sam Moss', 'Remove kim@example.com'], $page->filter('form[data-test="remove-member"] button')->each(static fn(Crawler $button): string => $button->text()));
    }

    public function testAMemberIsChosenFromThoseWhoAreNotInTheGroupAndTakenOutAgain(): void
    {
        StubGroupApi::join(StubGroupApi::KIM);
        $page = $this->get(self::CANDIDATES);
        self::assertResponseIsSuccessful();
        self::assertSame([['Sam Moss', 'sam@example.com'], [StubGroupApi::LEE, '']], self::people($page));
        self::assertCount(1, array_filter(StubIdentityApi::requests(), static fn(array $request): bool => str_contains($request['url'], 'notInGroup=' . StubGroupApi::GROUP_ID)));

        $this->browser->submit($page->filter(sprintf('form[data-user="%s"]', StubGroupApi::SAM))->form());

        self::assertResponseRedirects(self::CANDIDATES, Response::HTTP_SEE_OTHER);
        self::assertSame([StubGroupApi::KIM, StubGroupApi::SAM], StubGroupApi::membersOf());
        $page = $this->browser->followRedirect();
        self::assertSame([['success', 'The member is in the group now.']], FlashToasts::typesAndTitles($page));
        self::assertSame([[StubGroupApi::LEE, '']], self::people($page));

        $this->browser->submit($this->get(self::GROUP)->filter(sprintf('form[data-user="%s"]', StubGroupApi::KIM))->form());

        self::assertResponseRedirects(self::GROUP, Response::HTTP_SEE_OTHER);
        self::assertSame([StubGroupApi::SAM], StubGroupApi::membersOf());
        self::assertSame([['success', 'The member is no longer in the group.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testAnAdditionReturnsToItsPageOfTheCandidatesAndToTheFirstPastTheLast(): void
    {
        $page = $this->get(self::CANDIDATES . '?cursor=page-1');
        self::assertSame([[StubGroupApi::LEE, '']], self::people($page));

        $this->browser->submit($page->filter('form[data-test="add-member"]')->form());

        self::assertResponseRedirects(self::CANDIDATES . '?cursor=page-1', Response::HTTP_SEE_OTHER);
        $this->browser->followRedirect();
        self::assertResponseRedirects(self::CANDIDATES, Response::HTTP_SEE_OTHER);
        $page = $this->browser->followRedirect();
        self::assertSame([['success', 'The member is in the group now.']], FlashToasts::typesAndTitles($page));
        self::assertCount(2, self::people($page));

        StubGroupApi::join(StubGroupApi::SAM, StubGroupApi::KIM);
        self::assertStringContainsString('Everyone is in the group', $this->get(self::CANDIDATES)->filter('[data-test="empty-state"]')->text());
    }

    public function testAPagePastTheLastGroupOrMemberStartsAgainAtTheFirst(): void
    {
        StubGroupApi::join(StubGroupApi::SAM, StubGroupApi::KIM);

        foreach ([self::GROUPS, self::GROUP] as $url) {
            $this->get($url . '?cursor=page-1');
            self::assertResponseRedirects($url, Response::HTTP_SEE_OTHER);
        }
        self::assertCount(2, self::people($this->browser->followRedirect()));
    }

    public function testWhoLeftMeanwhileIsAToastOnThePageThatShowsWhoIsLeft(): void
    {
        StubGroupApi::join(StubGroupApi::KIM);
        $add = $this->get(self::CANDIDATES)->filter(sprintf('form[data-user="%s"]', StubGroupApi::SAM))->form();
        $remove = $this->get(self::GROUP)->filter('form[data-test="remove-member"]')->form();
        StubGroupApi::leaveTenant(StubGroupApi::SAM);
        StubGroupApi::leaveTenant(StubGroupApi::KIM);

        $this->browser->submit($add);
        self::assertResponseRedirects(self::CANDIDATES, Response::HTTP_SEE_OTHER);
        self::assertSame([['error', 'The membership in the tenant has already ended.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
        $this->browser->submit($remove);
        self::assertResponseRedirects(self::GROUP, Response::HTTP_SEE_OTHER);
        self::assertSame([['error', 'This member is no longer in the group.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testAFullGroupIsAToast(): void
    {
        StubIdentityApi::answer('PUT', sprintf('%sv1/tenants/%s/groups/%s/members/%s', StubIdentityApi::BASE_URI, StubIdentityApi::TENANT_ID, StubGroupApi::GROUP_ID, StubGroupApi::SAM), StubIdentityApi::problem(409, ['type' => 'group-full', 'title' => 'Group full', 'status' => 409]));

        $this->browser->submit($this->get(self::CANDIDATES)->filter(sprintf('form[data-user="%s"]', StubGroupApi::SAM))->form());

        self::assertSame([['error', 'The group has as many members as a group can have.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testTheDialogNamesTheMembersAndItsConfirmationDeletesTheGroupWithThem(): void
    {
        StubGroupApi::join(StubGroupApi::SAM, StubGroupApi::KIM);
        $page = $this->get(self::GROUP);
        $dialog = $page->filter('dialog[data-test="delete-dialog"]');
        self::assertStringContainsString('Delete Pruners?', $dialog->text());
        self::assertStringContainsString('2 members lose what the group allows them', $dialog->text());

        $this->submitDeletion($page);

        self::assertResponseRedirects(self::GROUPS, Response::HTTP_SEE_OTHER);
        self::assertCount(1, array_filter(StubIdentityApi::requests(), static fn(array $request): bool => str_ends_with($request['url'], '?confirm=true')));
        self::assertSame([], StubGroupApi::groups());
    }

    public function testTheDialogNamesTheRolesOfAGroupWithoutMembersAndDeletesItWithThem(): void
    {
        StubRoleApi::assign(StubRoleApi::ROLE_ID, StubGroupApi::GROUP_ID);
        StubRoleApi::assign(StubRoleApi::AUDITOR, StubGroupApi::GROUP_ID);
        $page = $this->get(self::GROUP);
        self::assertSame(['Auditor', 'Greeters'], $page->filter('dialog[data-test="delete-dialog"] [data-test="goes-along"] li')->each(static fn(Crawler $role): string => $role->text()));

        $this->submitDeletion($page);

        self::assertResponseRedirects(self::GROUPS, Response::HTTP_SEE_OTHER);
        self::assertSame([[], []], [StubGroupApi::groups(), StubRoleApi::assigneesOf()]);
    }

    public function testARoleIsAssignedToTheGroupAndTakenBackOnItsPage(): void
    {
        self::assertStringContainsString('No role is assigned to this group.', $this->get(self::GROUP)->filter('[data-test="held-roles"]')->text());
        $page = $this->get(self::GROUP . '/roles/assign?cursor=page-1');
        self::assertStringContainsString('These roles are not assigned to Pruners yet.', $page->filter('main')->text());

        $this->browser->submit($page->filter(sprintf('form[data-id="%s"]', StubRoleApi::ROLE_ID))->form());
        self::assertResponseRedirects(self::GROUP . '/roles/assign?cursor=page-1', Response::HTTP_SEE_OTHER);
        self::assertSame([StubGroupApi::GROUP_ID], StubRoleApi::assigneesOf());
        $this->browser->followRedirect();
        self::assertResponseRedirects(self::GROUP . '/roles/assign', Response::HTTP_SEE_OTHER, 'The later page is empty now.');
        self::assertSame([['success', 'The role is assigned.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));

        $page = $this->get(self::GROUP);
        self::assertSame(['Greeters'], $page->filter('[data-test="held-role"] a')->each(static fn(Crawler $role): string => $role->text()));
        $this->browser->submit($page->filter('form[data-test="unassign-role"]')->form());
        self::assertResponseRedirects(self::GROUP, Response::HTTP_SEE_OTHER);
        self::assertSame([], StubRoleApi::assigneesOf());
        self::assertSame([['success', 'The role is no longer assigned.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testWhoManagesTheGroupsAndNotTheRolesSeesTheRolesOfAGroupWithoutTheirActions(): void
    {
        StubIdentityApi::permissions(['can_view_tenant', 'can_view_members', 'can_manage_groups']);
        StubRoleApi::assign(StubRoleApi::ROLE_ID, StubGroupApi::GROUP_ID);

        $page = $this->get(self::GROUP);

        self::assertResponseIsSuccessful();
        self::assertSame(['Greeters'], $page->filter('[data-test="held-role"]')->each(static fn(Crawler $role): string => $role->text()));
        self::assertCount(0, $page->filter('[data-test="assign-roles"], [data-test="unassign-role"], [data-test="held-role"] a'));
        self::assertSame(['Members', 'Groups'], $this->get(self::GROUPS)->filter('[data-test="access-tabs"] a')->each(static fn(Crawler $tab): string => $tab->text()));
        $this->get(self::GROUP . '/roles/assign');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAMemberWhoJoinedSinceTheDialogWasShownKeepsTheGroup(): void
    {
        $page = $this->get(self::GROUP);
        self::assertStringContainsString('The group has no members.', $page->filter('dialog[data-test="delete-dialog"]')->text());
        StubGroupApi::join(StubGroupApi::SAM);

        $this->submitDeletion($page);

        self::assertResponseRedirects(self::GROUP, Response::HTTP_SEE_OTHER);
        $page = $this->browser->followRedirect();
        self::assertSame([['error', 'The group has members or roles now. Check them, then delete the group again.']], FlashToasts::typesAndTitles($page));
        self::assertCount(1, StubGroupApi::groups());
        $this->submitDeletion($page);
        self::assertSame([], StubGroupApi::groups());
    }

    /**
     * @param array<string, array<string, string>> $fields
     */
    #[TestWith(['/delete', ['delete_group' => ['confirmed' => 'yes']]])]
    #[TestWith(['/members/' . StubGroupApi::SAM . '/add', []])]
    #[TestWith(['/members/' . StubGroupApi::KIM . '/remove', []])]
    public function testAnActionFromAnotherOriginIsRefused(string $action, array $fields): void
    {
        StubGroupApi::join(StubGroupApi::KIM);

        $this->browser->request('POST', self::APP . self::GROUP . $action, $fields, server: ['HTTP_ORIGIN' => 'https://elsewhere.example', 'HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);
        self::assertSame([StubGroupApi::KIM], StubGroupApi::membersOf());
        self::assertCount(1, StubGroupApi::groups());
        self::assertSame([['error', 'This could not be done. Reload the page and try again.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    #[TestWith([self::GROUPS . '/01JF3Q7X8Y9Z0A1B2C3D4E5GZZ'])]
    #[TestWith([self::GROUPS . '/01JF3Q7X8Y9Z0A1B2C3D4E5GZZ/edit'])]
    #[TestWith([self::GROUPS . '/01JF3Q7X8Y9Z0A1B2C3D4E5GZZ/members/add'])]
    public function testAnUnknownGroupIsTheNotFoundPageWithItsText(string $url): void
    {
        $page = $this->get($url);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertStringContainsString('This group does not exist or was deleted.', $page->filter('main')->text());
    }

    public function testAUserWhoMayNotManageGroupsSeesNoEntryAndTheAccessDeniedPage(): void
    {
        StubIdentityApi::permissions(['can_view_tenant', 'can_view_members', 'can_manage_members', 'can_manage_roles', 'can_manage_tenant', 'can_view_audit_log']);

        foreach ([self::TENANT, self::TENANT . '/members'] as $url) {
            self::assertCount(0, $this->get($url)->filter(sprintf('a[href="%s"]', self::GROUPS)));
        }
        foreach ([self::GROUPS, self::GROUPS . '/new', self::GROUP, self::GROUP . '/edit', self::CANDIDATES] as $url) {
            $page = $this->get($url);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, $url);
            self::assertCount(0, $page->filter('[data-test="create-group"], [data-test="group-form"], [data-test="edit-group"], [data-test="delete-group"], [data-test="add-members"], [data-test="remove-member"], [data-test="add-member"]'), $url);
        }
    }

    private function get(string $path): Crawler
    {
        return $this->browser->request('GET', self::APP . $path);
    }

    private function submitDeletion(Crawler $page): void
    {
        $this->browser->submit($page->filter('form[data-test="delete-form"]')->form());
    }

    /**
     * @return list<array{string, string}> the name and the email of each row
     */
    private static function people(Crawler $page): array
    {
        /** @var list<array{string, string}> */
        return $page->filter('tbody tr')->each(static fn(Crawler $row): array => [$row->filter('td')->eq(0)->text(), $row->filter('td')->eq(1)->text()]);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function breadcrumbs(Crawler $page): array
    {
        return $page->filter('[data-test="breadcrumbs"] li[data-slot="breadcrumb-item"]')->each(static fn(Crawler $item): array => [trim($item->text()), $item->filter('a')->count() > 0 ? $item->filter('a')->attr('href') : null]);
    }
}
