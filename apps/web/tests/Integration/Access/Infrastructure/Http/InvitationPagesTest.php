<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Access\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Access\Application\View\Invitation;
use GardenManager\Web\Access\Infrastructure\Form\InvitationActionType;
use GardenManager\Web\Access\Infrastructure\Form\InvitationFilterType;
use GardenManager\Web\Access\Infrastructure\Form\InvitationType;
use GardenManager\Web\Access\Infrastructure\Http\AccessAction;
use GardenManager\Web\Access\Infrastructure\Http\CreateInvitationController;
use GardenManager\Web\Access\Infrastructure\Http\InvitationPages;
use GardenManager\Web\Access\Infrastructure\Http\InvitationsController;
use GardenManager\Web\Access\Infrastructure\Http\ResendInvitationController;
use GardenManager\Web\Access\Infrastructure\Http\RevokeInvitationController;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessProblemTypes;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessTexts;
use GardenManager\Web\Access\Infrastructure\Table\InvitationsTable;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubInvitationApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Response;

/**
 * The pages of the invitations of a tenant over StubInvitationApi: the list with its filter, the form, and the buttons
 * that send an invitation again and revoke it.
 */
#[CoversClass(InvitationsController::class)]
#[CoversClass(CreateInvitationController::class)]
#[CoversClass(ResendInvitationController::class)]
#[CoversClass(RevokeInvitationController::class)]
#[CoversClass(InvitationPages::class)]
#[CoversClass(InvitationType::class)]
#[CoversClass(InvitationActionType::class)]
#[CoversClass(InvitationFilterType::class)]
#[CoversClass(InvitationsTable::class)]
#[CoversClass(Invitation::class)]
#[CoversClass(AccessAction::class)]
#[CoversClass(AccessProblemTypes::class)]
#[CoversClass(AccessTexts::class)]
final class InvitationPagesTest extends WebTestCase
{
    use SignsIn;

    private const string TENANT = '/t/' . StubIdentityApi::TENANT_ID;
    private const string INVITATIONS = self::TENANT . '/invitations';
    private const string CREATE = self::INVITATIONS . '/new';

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
        foreach (StubIdentityApi::requests() as $request) {
            self::assertStringNotContainsString('example.com', $request['url'], 'An address is in a URL.');
        }
        $logged = array_filter(CapturedLog::records(), static fn(array $record): bool => str_contains(json_encode($record, JSON_THROW_ON_ERROR), 'example.com'));
        self::assertSame([], $logged, 'An address is in the log.');
    }

    public function testTheListShowsTheOpenInvitationsUnderATabOfItsOwn(): void
    {
        $page = $this->get(self::INVITATIONS);

        self::assertResponseIsSuccessful();
        self::assertSame([
            ['jo@example.com', 'Pending', 'Alex Gardener', '2026-12-23 10:15', '2026-12-30 10:15'],
            ['old@example.com', 'Expired', 'alex@example.com', '2026-12-23 10:15', '2026-12-01 09:30'],
        ], self::rows($page));
        self::assertSame(['Resend jo@example.com', 'Resend old@example.com'], $page->filter('[data-test="resend-invitation"] button')->each(static fn(Crawler $button): string => $button->text()));
        self::assertSame(['Revoke jo@example.com', 'Revoke old@example.com'], $page->filter('[data-test="revoke-invitation"]')->each(static fn(Crawler $button): string => $button->text()));
        self::assertSame([['Members', null], ['Invitations', 'page'], ['Groups', null], ['Roles', null]], $page->filter('[data-test="access-tabs"] a')->each(static fn(Crawler $tab): array => [$tab->text(), $tab->attr('aria-current')]));
        self::assertSame(['Access'], $page->filter('[data-test="navigation"] a[aria-current]')->each(static fn(Crawler $entry): string => $entry->text()));
        self::assertSame(self::CREATE, $page->filter('[data-test="invite"]')->attr('href'));
        self::assertSame(self::CREATE, $this->get(self::TENANT . '/members')->filter('[data-test="invite"]')->attr('href'));
    }

    public function testTheFilterShowsTheClosedInvitationsWithoutTheirAddressesAndActions(): void
    {
        StubInvitationApi::close(StubInvitationApi::PENDING, 'revoked');
        StubInvitationApi::close(StubInvitationApi::EXPIRED, 'accepted');
        self::assertStringContainsString('No open invitations', $this->get(self::INVITATIONS)->filter('[data-test="empty-state"]')->text());

        $form = $this->get(self::INVITATIONS)->filter('[data-test="invitation-filter"]')->form();
        $page = $this->browser->submit($form, ['state' => 'closed']);

        self::assertResponseIsSuccessful();
        self::assertSame([
            ['Address erased', 'Revoked', 'Alex Gardener', '2026-12-23 10:15', ''],
            ['Address erased', 'Accepted', 'alex@example.com', '2026-12-23 10:15', ''],
        ], self::rows($page));
        self::assertCount(0, $page->filter('tbody form, tbody button'));
        self::assertSame('closed', $page->filter('#state option[selected]')->attr('value'));

        StubInvitationApi::forgetAll();
        self::assertStringContainsString('No closed invitations', $this->get(self::INVITATIONS . '?state=closed')->filter('[data-test="empty-state"]')->text());
        $page = $this->get(self::INVITATIONS . '?state=pending');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertCount(1, $page->filter('[data-test="invitations-failed"]'));
        self::assertCount(1, $page->filter('#state_error'));
    }

    public function testAPagePastTheLastInvitationStartsAgainAndAnActionReturnsToItsPage(): void
    {
        StubInvitationApi::add('01JF3Q7X8Y9Z0A1B2C3D4E5J3C', 'kay@example.com', 'pending');
        $this->get(self::INVITATIONS . '?state=closed&cursor=page-3');
        self::assertResponseRedirects(self::INVITATIONS . '?state=closed', Response::HTTP_SEE_OTHER);
        $page = $this->get(self::INVITATIONS . '?cursor=page-1');
        self::assertSame(['old@example.com'], array_column(self::rows($page), 0));

        $this->browser->submit($page->filter('[data-test="resend-invitation"]')->form());

        self::assertResponseRedirects(self::INVITATIONS . '?cursor=page-1', Response::HTTP_SEE_OTHER);
        self::assertSame(['old@example.com'], StubInvitationApi::emails());
    }

    public function testInvitesAnAddressOnceAlsoWhenTheFormIsSentTwice(): void
    {
        $page = $this->get(self::CREATE);
        self::assertSame('Invite someone', $page->filter('main h1')->text());
        self::assertSame([['North plots', self::TENANT], ['Invitations', self::INVITATIONS], ['Invite someone', null]], $page->filter('[data-test="breadcrumbs"] li[data-slot="breadcrumb-item"]')->each(static fn(Crawler $item): array => [trim($item->text()), $item->filter('a')->count() > 0 ? $item->filter('a')->attr('href') : null]));
        $form = $this->filled($page, 'kay@example.com');

        foreach (['first', 'second'] as $time) {
            $this->browser->submit($form);
            self::assertResponseRedirects(self::INVITATIONS, Response::HTTP_SEE_OTHER, $time);
            self::assertSame([['success', 'The invitation is on its way.']], FlashToasts::typesAndTitles($this->browser->followRedirect()), $time);
        }

        self::assertSame(['kay@example.com'], StubInvitationApi::emails());
        self::assertSame(['kay@example.com', 'jo@example.com'], array_column(self::rows($this->get(self::INVITATIONS)), 0));
        $this->browser->submit($this->filled($this->get(self::CREATE), 'lou@example.com'));
        self::assertSame(['kay@example.com', 'lou@example.com'], StubInvitationApi::emails(), 'Another form is another invitation.');
    }

    public function testAnAddressThatIsNoneShowsTheErrorAtItsField(): void
    {
        $page = $this->browser->submit($this->filled($this->get(self::CREATE), 'nobody'));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertCount(1, $page->filter('#invitation_email[aria-invalid="true"][value="nobody"]'));
        self::assertNotSame('', $page->filter('#invitation_email_error')->text());
        self::assertCount(0, $page->filter('[data-test="resend-open"]'));
        self::assertSame([], StubInvitationApi::emails());
    }

    public function testAnAddressWithAnOpenInvitationSaysSoAndOffersToSendThatOneAgain(): void
    {
        $page = $this->browser->submit($this->filled($this->get(self::CREATE), 'old@example.com'));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('There is an open invitation for this address already.', $page->filter('[data-test="invitation-form"]')->text());
        self::assertStringNotContainsString('The detail of the API.', $page->text());
        self::assertSame('Resend to old@example.com', $page->filter('[data-test="resend-open"]')->text());
        self::assertSame($page->filter('[data-test="resend-open-form"]')->attr('id'), $page->filter('[data-test="resend-open"]')->attr('form'));
        self::assertSame([], StubInvitationApi::emails());

        $this->browser->submit($page->filter('[data-test="resend-open-form"]')->form());

        self::assertResponseRedirects(self::INVITATIONS, Response::HTTP_SEE_OTHER);
        self::assertSame([['success', 'The invitation is on its way again. Its earlier link no longer works.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
        self::assertSame(['old@example.com'], StubInvitationApi::emails());
        self::assertSame('pending', StubInvitationApi::statuses()[StubInvitationApi::EXPIRED] ?? null);
    }

    public function testTheAddressOfAMemberIsRefusedAtTheFormAndForAnInvitationSentAgain(): void
    {
        $page = $this->browser->submit($this->filled($this->get(self::CREATE), 'sam@example.com'));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('A member of the tenant has this email address already.', $page->filter('[data-test="invitation-form"]')->text());
        self::assertCount(0, $page->filter('[data-test="resend-open"]'));

        StubInvitationApi::add(StubInvitationApi::PENDING, 'sam@example.com', 'pending');
        $this->browser->submit($this->get(self::INVITATIONS)->filter('[data-test="resend-invitation"]')->first()->form());
        self::assertSame([['error', 'A member of the tenant has this email address already.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
        self::assertSame([], StubInvitationApi::emails());
    }

    public function testSendsAnInvitationAgainOncePerButton(): void
    {
        $resend = $this->get(self::INVITATIONS)->filter('[data-test="resend-invitation"]')->first()->form();

        foreach (['first', 'second'] as $time) {
            $this->browser->submit($resend);
            self::assertResponseRedirects(self::INVITATIONS, Response::HTTP_SEE_OTHER, $time);
        }
        self::assertSame(['jo@example.com'], StubInvitationApi::emails());

        $this->browser->submit($this->browser->followRedirect()->filter('[data-test="resend-invitation"]')->first()->form());
        self::assertSame(['jo@example.com', 'jo@example.com'], StubInvitationApi::emails());
    }

    public function testTheDialogNamesTheAddressAndRevokesTheInvitation(): void
    {
        $page = $this->get(self::INVITATIONS);
        $dialog = $page->filter('[data-test="revoke-dialog"]')->first();
        self::assertStringContainsString('Revoke the invitation of jo@example.com?', $dialog->text());
        self::assertSame($dialog->attr('id'), $page->filter('[data-test="revoke-invitation"]')->first()->attr('commandfor'));

        $this->browser->submit($dialog->filter('[data-test="revoke-form"]')->form());

        self::assertResponseRedirects(self::INVITATIONS, Response::HTTP_SEE_OTHER);
        $page = $this->browser->followRedirect();
        self::assertSame([['success', 'The invitation was revoked. Its link no longer works.']], FlashToasts::typesAndTitles($page));
        self::assertSame(['old@example.com'], array_column(self::rows($page), 0));
        self::assertSame([['Address erased', 'Revoked']], array_map(static fn(array $row): array => array_slice($row, 0, 2), self::rows($this->get(self::INVITATIONS . '?state=closed'))));
        self::assertSame([], StubInvitationApi::emails());
    }

    #[TestWith(['accepted', 'This invitation was accepted or revoked meanwhile.'])]
    #[TestWith(['revoked', 'This invitation was accepted or revoked meanwhile.'])]
    #[TestWith([null, 'This invitation does not exist.'])]
    public function testAnInvitationThatIsGoneMeanwhileIsAToastOnTheList(?string $status, string $toast): void
    {
        $page = $this->get(self::INVITATIONS);
        $actions = [$page->filter('[data-test="resend-invitation"]')->first()->form(), $page->filter('[data-test="revoke-form"]')->first()->form()];
        null === $status ? StubInvitationApi::forgetAll() : StubInvitationApi::close(StubInvitationApi::PENDING, $status);

        foreach ($actions as $action) {
            $this->browser->submit($action);
            self::assertResponseRedirects(self::INVITATIONS, Response::HTTP_SEE_OTHER);
            self::assertSame([['error', $toast]], FlashToasts::typesAndTitles($this->browser->followRedirect()));
        }
        self::assertSame([], StubInvitationApi::emails());
    }

    #[TestWith([1, 'Try again in about 1 minute.'])]
    #[TestWith([2341, 'Try again in about 40 minutes.'])]
    #[TestWith([5400, 'Try again in about 90 minutes.'])]
    #[TestWith([5401, 'Try again in about 2 hours.'])]
    #[TestWith([86400, 'Try again in about 24 hours.'])]
    #[TestWith([0, 'Try again later.'])]
    public function testTheLimitOfTheEmailsSaysWhenToTryAgainAndKeepsTheAddress(int $retryAfter, string $wait): void
    {
        $toast = [['error', 'No more invitations can be sent for now. ' . $wait]];
        $resend = $this->get(self::INVITATIONS)->filter('[data-test="resend-invitation"]')->first()->form();
        StubInvitationApi::limit($retryAfter);

        $page = $this->browser->submit($this->filled($this->get(self::CREATE), 'kay@example.com'));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($toast, FlashToasts::typesAndTitles($page));
        self::assertSame('kay@example.com', $page->filter('#invitation_email')->attr('value'));
        $this->browser->submit($resend);
        self::assertSame($toast, FlashToasts::typesAndTitles($this->browser->followRedirect()));
        self::assertSame([], StubInvitationApi::emails());
    }

    public function testAnActionWithoutItsKeyIsAGenericToast(): void
    {
        $resend = $this->get(self::INVITATIONS)->filter('[data-test="resend-invitation"]')->first()->form();
        $resend->remove('invitation_action[idempotencyKey]');

        $this->browser->submit($resend);

        self::assertCount(1, FlashToasts::typesAndTitles($this->browser->followRedirect()));
        self::assertSame([], StubInvitationApi::emails());
    }

    public function testWhoDoesNotManageTheMembersSeesNeitherThePagesNorTheirEntryAndEveryRequestIsRefused(): void
    {
        $page = $this->get(self::INVITATIONS);
        $actions = [$this->filled($this->get(self::CREATE), 'kay@example.com'), $page->filter('[data-test="resend-invitation"]')->first()->form(), $page->filter('[data-test="revoke-form"]')->first()->form()];
        StubIdentityApi::permissions(['can_view_tenant', 'can_view_members', 'can_manage_groups', 'can_manage_roles']);

        $members = $this->get(self::TENANT . '/members');
        self::assertSame(['Members', 'Groups', 'Roles'], $members->filter('[data-test="access-tabs"] a')->each(static fn(Crawler $tab): string => $tab->text()));
        self::assertCount(0, $members->filter('[data-test="invite"]'));
        foreach ([self::INVITATIONS, self::INVITATIONS . '?state=closed', self::CREATE] as $url) {
            $this->get($url);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, $url);
        }
        foreach ($actions as $action) {
            $this->browser->submit($action);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }
        self::assertSame([], StubInvitationApi::emails());
        self::assertSame(['expired', 'pending'], array_values(StubInvitationApi::statuses()));
    }

    /**
     * @return list<list<string>> the cells of each row without its actions
     */
    private static function rows(Crawler $page): array
    {
        return $page->filter('[data-test="invitations"] tbody tr')->each(static fn(Crawler $row): array => array_slice($row->filter('td')->each(static fn(Crawler $cell): string => $cell->text()), 0, 5));
    }

    private function filled(Crawler $page, string $email): Form
    {
        return $page->filter('[data-test="invitation-form"]')->form(['invitation[email]' => $email]);
    }

    private function get(string $path): Crawler
    {
        return $this->browser->request('GET', self::APP . $path);
    }
}
