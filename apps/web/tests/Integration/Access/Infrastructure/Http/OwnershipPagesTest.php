<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Access\Infrastructure\Http;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Web\Access\Infrastructure\Form\ConfirmedNameType;
use GardenManager\Web\Access\Infrastructure\Form\DemoteOwnerType;
use GardenManager\Web\Access\Infrastructure\Form\PromoteMemberType;
use GardenManager\Web\Access\Infrastructure\Form\TransferOwnershipType;
use GardenManager\Web\Access\Infrastructure\Http\DemoteOwnerController;
use GardenManager\Web\Access\Infrastructure\Http\MemberPage;
use GardenManager\Web\Access\Infrastructure\Http\PromoteMemberController;
use GardenManager\Web\Access\Infrastructure\Http\TransferOwnershipController;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessProblemTypes;
use GardenManager\Web\Tests\Fixture\FlashToasts;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubGroupApi;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * The dialogs of the page of a member that change who owns the tenant, over StubGroupApi.
 */
#[CoversClass(MemberPage::class)]
#[CoversClass(PromoteMemberController::class)]
#[CoversClass(TransferOwnershipController::class)]
#[CoversClass(DemoteOwnerController::class)]
#[CoversClass(ConfirmedNameType::class)]
#[CoversClass(PromoteMemberType::class)]
#[CoversClass(TransferOwnershipType::class)]
#[CoversClass(DemoteOwnerType::class)]
#[CoversClass(AccessProblemTypes::class)]
final class OwnershipPagesTest extends WebTestCase
{
    use SignsIn;

    private const string TENANT = '/t/' . StubIdentityApi::TENANT_ID;
    private const string MEMBERS = self::TENANT . '/members';
    private const string SAM = self::MEMBERS . '/' . StubGroupApi::SAM;
    private const string KIM = self::MEMBERS . '/' . StubGroupApi::KIM;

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
        StubGroupApi::joinTenant(self::ALICE, 'Alice Example');
        StubGroupApi::own(self::ALICE);
    }

    protected function assertPostConditions(): void
    {
        self::assertNotContains('Translation not found.', CapturedLog::messages(), 'a translation of the page is missing');
    }

    public function testAMemberBecomesAnOwnerOnceTheirNameIsTyped(): void
    {
        $dialog = $this->get(self::SAM)->filter('[data-test="promote-member-dialog"]');
        self::assertSame('Make Sam Moss an owner of North plots?', $dialog->filter('[data-slot="dialog-title"]')->text());
        self::assertSame('Sam Moss gets every permission in the tenant at once. An owner can demote and remove every other owner, you included.', $dialog->filter('[data-slot="dialog-description"]')->text());
        self::assertSame('Type Sam Moss to confirm*', $dialog->filter('label')->text());

        $this->browser->submit($dialog->filter('form')->form(['promote_member[name]' => ' Sam  Moss ']));

        self::assertResponseRedirects(self::SAM, Response::HTTP_SEE_OTHER);
        self::assertSame([self::ALICE, StubGroupApi::SAM], StubGroupApi::owners());
        $page = $this->browser->followRedirect();
        self::assertSame([['success', 'The member is an owner now.']], FlashToasts::typesAndTitles($page));
        self::assertSame('Owner', $page->filter('[data-test="membership"]')->text());
        self::assertSame(['demote-owner', 'remove-member'], self::offered($page));
    }

    public function testANewLoginDoesNotRestoreWhatWasTypedToConfirm(): void
    {
        $page = $this->get(self::SAM);

        self::assertSame(['false', 'false'], $page->filter('[data-test="promote-member-form"], [data-test="transfer-ownership-form"]')->each(static fn(Crawler $form): ?string => $form->attr('data-keep')));
        self::assertSame(self::ALICE, $page->filter('[data-test="kept-forms"]')->attr('data-kept-forms-user-value'), 'the values belong to the signed-in user');
        self::assertSame('false', $page->filter('[data-test="kept-forms"]')->attr('data-kept-forms-error-page-value'));
    }

    public function testAnotherNameChangesNothingAndShowsTheOpenDialogWithTheErrorAtItsField(): void
    {
        foreach ([['promote-member', 'promote_member'], ['transfer-ownership', 'transfer_ownership']] as [$test, $form]) {
            foreach (['sam moss', 'Sam', ''] as $typed) {
                $this->browser->submit($this->get(self::SAM)->filter(sprintf('form[data-test="%s-form"]', $test))->form([$form . '[name]' => $typed]));

                self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
                $page = $this->browser->getCrawler();
                self::assertSame('This is not the name of the member. Type it as it is shown.', $page->filter(sprintf('#%s_name_error', $form))->text());
                self::assertSame($typed, $page->filter(sprintf('#%s_name', $form))->attr('value') ?? '');
                self::assertSame([$test . '-dialog'], $page->filter('[data-slot="dialog"][data-dialog-open-value="true"] dialog')->each(static fn(Crawler $dialog): ?string => $dialog->attr('data-test')));
                self::assertSame([self::ALICE], StubGroupApi::owners());
            }
        }
    }

    public function testAnOwnerHandsTheTenantOverAndSeesWhatTheyStillMay(): void
    {
        $form = $this->get(self::SAM)->filter('form[data-test="transfer-ownership-form"]')->form(['transfer_ownership[name]' => 'Sam Moss']);
        self::assertSame(self::ALICE, $form->getValues()['transfer_ownership[fromUserId]'] ?? null);

        $this->browser->submit($form);

        self::assertResponseRedirects(self::TENANT, Response::HTTP_SEE_OTHER);
        self::assertSame([StubGroupApi::SAM], StubGroupApi::owners());
        $sent = array_values(array_filter(StubIdentityApi::requests(), static fn(array $request): bool => str_ends_with($request['url'], '/transfer-ownership')));
        self::assertCount(1, $sent);
        self::assertSame($form->getValues()['transfer_ownership[idempotencyKey]'] ?? null, $sent[0]['headers']['idempotency-key'][0] ?? null);
        self::assertSame([['success', 'The ownership was transferred.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testAnAdminOfTheOrganizationChoosesWhichOfSeveralOwnersIsReplaced(): void
    {
        StubGroupApi::leaveTenant(self::ALICE);
        StubGroupApi::joinTenant(StubGroupApi::KIM, 'Kim Reed', 'kim@example.com');
        StubGroupApi::own(StubGroupApi::KIM, StubGroupApi::LEE);
        $page = $this->get(self::SAM);
        self::assertStringEndsWith('An owner can demote and remove every other owner.', $page->filter('[data-test="promote-member-dialog"] [data-slot="dialog-description"]')->text());
        $form = $page->filter('form[data-test="transfer-ownership-form"]')->form(['transfer_ownership[name]' => 'Sam Moss']);
        self::assertSame(['Choose an owner', 'Kim Reed (kim@example.com)', StubGroupApi::LEE], $page->filter('#transfer_ownership_fromUserId option')->each(static fn(Crawler $option): string => $option->text()));
        self::assertSame('', $form->getValues()['transfer_ownership[fromUserId]'] ?? null);

        $form->setValues(['transfer_ownership[fromUserId]' => StubGroupApi::KIM]);
        $this->browser->submit($form);

        self::assertResponseRedirects(self::SAM, Response::HTTP_SEE_OTHER);
        self::assertSame([StubGroupApi::LEE, StubGroupApi::SAM], StubGroupApi::owners());

        StubGroupApi::own(StubGroupApi::KIM);
        self::assertSame(StubGroupApi::KIM, $this->get(self::SAM)->filter('#transfer_ownership_fromUserId option[selected]')->attr('value'), 'The only owner is chosen.');
    }

    public function testARefusedFormWhoseDialogIsGoneIsAToastOnThePageOfTheMember(): void
    {
        StubGroupApi::own(StubGroupApi::KIM);
        $page = $this->get(self::SAM);
        $promote = $page->filter('form[data-test="promote-member-form"]')->form(['promote_member[name]' => 'Sam']);
        $transfer = $page->filter('form[data-test="transfer-ownership-form"]')->form(['transfer_ownership[name]' => 'Sam Moss']);
        $this->browser->submit($transfer);
        $this->browser->followRedirect();
        self::assertSame([StubGroupApi::SAM], StubGroupApi::owners());

        foreach ([$promote, $transfer] as $late) {
            $this->browser->submit($late);
            self::assertResponseRedirects(self::SAM, Response::HTTP_SEE_OTHER);
            self::assertSame([['error', 'This member is an owner already.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
        }

        StubGroupApi::own(StubGroupApi::KIM);
        StubIdentityApi::permissions(['can_view_tenant', 'can_view_members']);
        $this->browser->submit($promote);
        self::assertResponseRedirects(self::SAM, Response::HTTP_SEE_OTHER);
        self::assertSame([['error', 'Only an owner or an admin of the organization can change who owns the tenant.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testATransferFromSomeoneWhoIsNoOwnerAnyMoreShowsTheOwnersThereAre(): void
    {
        StubGroupApi::own(StubGroupApi::KIM, StubGroupApi::LEE);
        $form = $this->get(self::SAM)->filter('form[data-test="transfer-ownership-form"]')->form(['transfer_ownership[name]' => 'Sam Moss', 'transfer_ownership[fromUserId]' => StubGroupApi::KIM]);
        StubGroupApi::own(StubGroupApi::LEE);

        $this->browser->submit($form);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $page = $this->browser->getCrawler();
        self::assertCount(1, $page->filter('#transfer_ownership_fromUserId_error'));
        self::assertSame(['Choose an owner', StubGroupApi::LEE], $page->filter('#transfer_ownership_fromUserId option')->each(static fn(Crawler $option): string => $option->text()));
        self::assertSame([StubGroupApi::LEE], StubGroupApi::owners());
    }

    public function testATransferWithoutAnOwnerIsRefusedAtItsField(): void
    {
        StubGroupApi::own(StubGroupApi::KIM, StubGroupApi::LEE);

        $this->browser->submit($this->get(self::SAM)->filter('form[data-test="transfer-ownership-form"]')->form(['transfer_ownership[name]' => 'Sam Moss']));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('This field is required.', $this->browser->getCrawler()->filter('#transfer_ownership_fromUserId_error')->text());
        self::assertSame([StubGroupApi::KIM, StubGroupApi::LEE], StubGroupApi::owners());
    }

    public function testAnOwnerBecomesAMemberAndOneWhoStepsDownSeesWhatTheyStillMay(): void
    {
        StubGroupApi::own(self::ALICE, StubGroupApi::SAM);
        $dialog = $this->get(self::SAM)->filter('[data-test="demote-owner-dialog"]');
        self::assertSame('Take the ownership of North plots from Sam Moss?', $dialog->filter('[data-slot="dialog-title"]')->text());
        $this->browser->submit($dialog->filter('form')->form());
        self::assertResponseRedirects(self::SAM, Response::HTTP_SEE_OTHER);
        self::assertSame([self::ALICE], StubGroupApi::owners());
        self::assertSame([['success', 'The owner is a member now.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));

        StubGroupApi::own(self::ALICE, StubGroupApi::SAM);
        $page = $this->get(self::MEMBERS . '/' . self::ALICE);
        self::assertSame(['Give up ownership', 'Give up the ownership of North plots?'], [$page->filter('[data-test="demote-owner"]')->text(), $page->filter('[data-test="demote-owner-dialog"] [data-slot="dialog-title"]')->text()]);
        $form = $page->filter('form[data-test="demote-owner-form"]')->form();
        $this->browser->submit($form);
        self::assertResponseRedirects(self::TENANT, Response::HTTP_SEE_OTHER);
        self::assertSame([StubGroupApi::SAM], StubGroupApi::owners());
        self::assertSame([['success', 'You are a member of North plots now.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'the most owners' => [409, 'tenant-owners-full', 'The tenant has as many owners as a tenant can have. Transfer the ownership of one of them instead.'];
        yield 'an owner already' => [409, 'already-owner', 'This member is an owner already.'];
        yield 'no owner any more' => [404, 'tenant-owner-not-found', 'This user is no longer an owner of the tenant.'];
        yield 'the last owner' => [409, 'tenant-last-owner', 'This is the last owner of the tenant. Make someone else an owner first.'];
        yield 'demoted meanwhile' => [403, 'ownership-change-not-allowed', 'Only an owner or an admin of the organization can change who owns the tenant.'];
    }

    #[DataProvider('refusals')]
    public function testARefusalIsAToastOnThePageOfTheMember(int $status, string $type, string $toast): void
    {
        $page = $this->get(self::SAM);
        StubIdentityApi::answer('PUT', $this->api('owners/' . StubGroupApi::SAM), StubGroupApi::problem($status, $type));
        $this->browser->submit($page->filter('form[data-test="promote-member-form"]')->form(['promote_member[name]' => 'Sam Moss']));
        self::assertResponseRedirects(self::SAM, Response::HTTP_SEE_OTHER);
        self::assertSame([['error', $toast]], FlashToasts::typesAndTitles($this->browser->followRedirect()));

        StubGroupApi::own(self::ALICE, StubGroupApi::KIM);
        $page = $this->get(self::KIM);
        StubIdentityApi::answer('DELETE', $this->api('owners/' . StubGroupApi::KIM), StubGroupApi::problem($status, $type));
        $this->browser->submit($page->filter('form[data-test="demote-owner-form"]')->form());
        self::assertResponseRedirects(self::KIM, Response::HTTP_SEE_OTHER);
        self::assertSame([['error', $toast]], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testAnActionOnAMemberWhoLeftMeanwhileReturnsToTheMembers(): void
    {
        StubGroupApi::own(self::ALICE, StubGroupApi::SAM);
        $demote = $this->get(self::SAM)->filter('form[data-test="demote-owner-form"]')->form();
        StubGroupApi::own(self::ALICE);
        StubGroupApi::leaveTenant(StubGroupApi::SAM);

        $this->browser->submit($demote);

        self::assertResponseRedirects(self::MEMBERS, Response::HTTP_SEE_OTHER);
        self::assertSame([['error', 'The membership in the tenant has already ended.']], FlashToasts::typesAndTitles($this->browser->followRedirect()));
    }

    public function testTheDialogsShowOnlyToWhoManagesTheTenant(): void
    {
        StubGroupApi::own(self::ALICE, StubGroupApi::KIM);
        self::assertSame(['promote-member', 'transfer-ownership', 'remove-member'], self::offered($this->get(self::SAM)));
        self::assertSame(['demote-owner', 'remove-member'], self::offered($this->get(self::KIM)));

        StubIdentityApi::permissions(['can_view_tenant', 'can_view_members', 'can_manage_members']);
        self::assertSame(['remove-member'], $this->get(self::SAM)->filter('main header [data-slot="dialog-trigger"]')->each(static fn(Crawler $trigger): ?string => $trigger->attr('data-test')));
        self::assertCount(0, $this->get(self::KIM)->filter('main header [data-slot="dialog-trigger"]'));
        self::assertSame([], array_filter(array_column(array_slice(StubIdentityApi::requests(), -4), 'url'), static fn(string $url): bool => str_ends_with($url, '/owners')));
    }

    /**
     * @phpstan-impure
     *
     * @return list<string|null>
     */
    private static function offered(Crawler $page): array
    {
        return $page->filter('main header [data-slot="dialog-trigger"]')->each(static fn(Crawler $trigger): ?string => $trigger->attr('data-test'));
    }

    private function api(string $path): string
    {
        return sprintf('%sv1/tenants/%s/%s', StubIdentityApi::BASE_URI, StubIdentityApi::TENANT_ID, $path);
    }

    private function get(string $path): Crawler
    {
        return $this->browser->request('GET', self::APP . $path);
    }
}
