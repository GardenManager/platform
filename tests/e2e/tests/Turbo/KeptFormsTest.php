<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Turbo;

use GardenManager\E2e\Arrival;
use GardenManager\E2e\Environment;
use GardenManager\E2e\ExpiredLogin;
use GardenManager\E2e\PageMark;
use GardenManager\E2e\ProviderLogin;
use GardenManager\E2e\ProviderUsers;
use GardenManager\E2e\Tests\Tenancy\TenancyTestCase;
use GardenManager\E2e\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Playwright\Page\PageInterface;

/**
 * What a user entered into a form while the login expired: it waits in the session storage of the tab during the new
 * login and comes back into the form, for the same user, once and for 15 minutes.
 */
final class KeptFormsTest extends TenancyTestCase
{
    private const string RESTORED = 'What you had entered is back. It is not saved yet.';
    private const string INCOMPLETE = 'Not everything you had entered could be restored. Check the form before you save it.';
    private const string EXPIRED = 'Your session expired, so you were signed in again.';
    private const string STORED = '() => sessionStorage.getItem("gm-kept-forms")';
    private const string VALUES = '() => { const {elements} = document.querySelector("[data-test=plant-form]"); return JSON.stringify(["name", "notes", "zone", "plantedOn", "perennial"].map((name) => { const field = elements[`plant[${name}]`]; return field.type === "checkbox" ? field.checked : field.value; })); }';

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function endings(): iterable
    {
        yield 'submitted after the session ended' => [false, true];
        yield 'submitted while the refresh is refused' => [true, true];
        yield 'a frame loads after the session ended' => [false, false];
    }

    #[DataProvider('endings')]
    public function testTheValuesAreBackAfterTheLoginAndNothingWasSubmitted(bool $refused, bool $submitted): void
    {
        $user = $this->newUser('Robin Example');
        [$page, $tenant] = $this->signUp($user);
        $path = sprintf('/t/%s/roles/new', $tenant);
        $this->open($page, $path);
        $page->locator('#role_name')->fill('Gärtner "<b>');
        $page->locator('#role_can_manage_groups')->check();
        $key = $page->locator('input[name="role[idempotencyKey]"]')->inputValue();
        ExpiredLogin::end($page, $refused);
        ExpiredLogin::forgetProvider($page);

        if ($submitted) {
            $this->testId($page, 'role-submit')->click();
        } else {
            $page->evaluate(self::loadFrame($tenant));
        }
        $this->signInAgain($page, $user, $path);

        $this->told($page, self::EXPIRED);
        $this->told($page, self::RESTORED);
        $this->expect($page->locator('#role_name'))->toHaveValue('Gärtner "<b>');
        $this->expect($page->locator('#role_can_manage_groups'))->toBeChecked();
        $this->expect($page->locator('#role_can_manage_roles'))->not()->toBeChecked();
        self::assertSame($key, $page->locator('input[name="role[idempotencyKey]"]')->inputValue(), 'the form keeps its idempotency key');
        self::assertNull($page->evaluate(self::STORED), 'the values are restored once');
        $list = $page->context()->newPage();
        $list->goto(Environment::app(sprintf('/t/%s/roles', $tenant)));
        $this->expect($this->testId($list, 'role-link')->first())->toBeVisible();
        self::assertStringNotContainsString('Gärtner', (string) $list->content(), 'nothing was submitted');

        $this->testId($page, 'role-submit')->click();

        $this->expect($page->locator('main h1'))->toHaveExactText('Gärtner "<b>');
    }

    public function testTheValuesAreBackAfterAnAdministratorEndedTheSessionAtTheProvider(): void
    {
        $user = $this->newUser('Robin Example');
        [$page] = $this->signUp($user);
        $this->open($page, '/organizations/new');
        $page->locator('#organization_name')->fill('Secret Garden');

        ProviderUsers::endSessions($user);
        // A request as Turbo sends it, whose answer the page does not act on.
        Arrival::await(
            static fn(): ?bool => 401 === $page->evaluate('async () => (await fetch("/welcome", {headers: {"X-Turbo-Request-Id": "e2e"}})).status') ? true : null,
            static fn(int $seconds): string => sprintf('The session of web did not end within %d s of that of the provider.', $seconds),
        );
        $this->testId($page, 'organization-form')->locator('button[type="submit"]')->click();
        $this->signInAgain($page, $user, '/organizations/new');

        $this->told($page, self::EXPIRED);
        $this->told($page, self::RESTORED);
        $this->expect($page->locator('#organization_name'))->toHaveValue('Secret Garden');
    }

    public function testARecordThatChangedMeanwhileStillEndsInTheConflict(): void
    {
        $user = $this->newUser('Robin Example');
        [$page, $tenant] = $this->signUp($user);
        $page->goto(Environment::app(sprintf('/t/%s/groups/new', $tenant)));
        $page->locator('#group_name')->fill('Pruners');
        $this->testId($page, 'group-submit')->click();
        $this->expect($this->testId($page, 'member-count'))->toHaveExactText('No members');
        $group = $page->url();
        $path = parse_url($group, PHP_URL_PATH) . '/edit';
        $other = $this->newTabOf($page);
        $other->goto($group . '/edit');
        $this->open($page, $path);
        $page->locator('#group_name')->fill('Cutters');
        $other->locator('#group_name')->fill('Orchard');
        $this->testId($other, 'group-submit')->click();
        $other->waitForURL($group);
        ExpiredLogin::end($page, false);
        ExpiredLogin::forgetProvider($page);

        $this->testId($page, 'group-submit')->click();
        $this->signInAgain($page, $user, $path);
        $this->told($page, self::RESTORED);
        $this->testId($page, 'group-submit')->click();

        $this->expect($this->testId($page, 'form-errors'))->toContainText('Someone else changed this in the meantime.');
        $this->expect($page->locator('#group_name'))->toHaveValue('Cutters');
        $this->expect($this->testId($page, 'saved-value'))->toHaveExactText('Saved value: Orchard');
        $other->reload();
        $this->expect($other->locator('main h1'))->toHaveExactText('Orchard');
    }

    public function testEveryKindOfFieldComesBack(): void
    {
        $user = $this->newUser('Robin Example');
        [$page, $tenant] = $this->signUp($user);
        $this->open($page, '/_components/form');
        $page->locator('#plant_name')->fill('Basil');
        $page->locator('#plant_notes')->fill("First line\nSecond line");
        $page->locator('#plant_zone')->selectOption('2');
        $page->locator('#plant_plantedOn')->fill('2026-05-04');
        $page->locator('#plant_perennial')->click();
        $entered = $page->evaluate(self::VALUES);
        ExpiredLogin::end($page, false);
        ExpiredLogin::forgetProvider($page);

        $page->evaluate(self::loadFrame($tenant));
        $this->signInAgain($page, $user, '/_components/form');

        $this->told($page, self::RESTORED);
        self::assertSame($entered, $page->evaluate(self::VALUES));
        self::assertStringContainsString('"2","2026-05-04"', is_string($entered) ? $entered : '');
    }

    /**
     * Keeps and restores on one page, since no screen has such fields: the page leaves for the login in name only.
     */
    public function testFieldsThatShareANameGetTheirOwnValuesBack(): void
    {
        [$page] = $this->signUp($this->newUser('Robin Example'));
        $this->open($page, '/organizations/new');

        $values = $page->evaluate(<<<'JS'
            async () => {
                const form = document.querySelector('[data-test="organization-form"]');
                form.insertAdjacentHTML('beforeend', '<input name="tags[]"><input name="tags[]">');
                const tags = [...form.elements['tags[]']];
                tags.forEach((tag, index) => { tag.value = `tag ${index}`; });
                document.documentElement.dispatchEvent(new CustomEvent('session-expiry:leave', {bubbles: true}));
                tags.forEach((tag) => { tag.value = ''; });
                const controller = document.querySelector('[data-test="kept-forms"]');
                const next = controller.nextSibling;
                controller.remove();
                await new Promise((resolve) => setTimeout(resolve, 50));
                document.body.insertBefore(controller, next);
                await new Promise((resolve) => setTimeout(resolve, 50));

                return tags.map((tag) => tag.value);
            }
            JS);

        self::assertSame(['tag 0', 'tag 1'], $values);
        $this->told($page, self::RESTORED);
    }

    public function testValuesThatTheApiRefusedBeforeAreKeptToo(): void
    {
        $user = $this->newUser('Robin Example');
        [$page, $tenant] = $this->signUp($user);
        $path = sprintf('/t/%s/invitations/new', $tenant);
        $this->open($page, $path);
        $page->locator('#invitation_email')->fill('no address');
        $this->testId($page, 'invitation-submit')->click();
        $this->expect($page->locator('#invitation_email_error'))->toBeVisible();
        ExpiredLogin::end($page, false);
        ExpiredLogin::forgetProvider($page);

        $this->testId($page, 'invitation-submit')->click();
        $this->signInAgain($page, $user, $path);

        $this->told($page, self::RESTORED);
        $this->expect($page->locator('#invitation_email'))->toHaveValue('no address');
    }

    public function testAnotherUserSeesNothing(): void
    {
        [$page] = $this->signUp($this->newUser('Robin Example'));
        $other = $this->newUser('Kim Example');
        $this->enterOrganization($page);

        $this->signInAgain($page, $other, '/organizations/new');

        $this->told($page, self::EXPIRED);
        $this->expect($page->locator('#organization_name'))->toHaveValue('');
        self::assertNull($page->evaluate(self::STORED));
        self::assertStringNotContainsString('Secret Garden', (string) $page->content());
        $this->expect($this->testId($page, 'toaster'))->not()->toContainText(self::RESTORED);
    }

    public function testNoPasswordTokenOrFieldThatOptedOutReachesTheStorage(): void
    {
        $user = $this->newUser('Robin Example');
        [$page] = $this->signUp($user);
        $this->enterOrganization($page, <<<'JS'
            () => {
                const form = document.querySelector('[data-test="organization-form"]');
                form.insertAdjacentHTML('beforeend', '<input type="password" name="e2e_password"><input type="hidden" name="e2e_token" value="token-secret"><div data-keep="false"><input name="e2e_opted_out"></div><input type="file" name="e2e_file">');
                form.elements.e2e_password.value = 'password-secret';
                form.elements.e2e_opted_out.value = 'opted-out-secret';
                form.elements['organization[_token]'].value = 'csrf-secret';
                const files = new DataTransfer();
                files.items.add(new File(['x'], 'file-secret.txt'));
                form.elements.e2e_file.files = files.files;
            }
            JS);

        // The gallery is a page of the same origin that needs no login, so the storage of the tab shows there.
        $page->goto(Environment::app('/_components'));
        $stored = $page->evaluate('() => JSON.stringify([Object.entries(sessionStorage), Object.entries(localStorage)])');

        self::assertIsString($stored);
        self::assertStringContainsString('Secret Garden', $stored);
        self::assertStringNotContainsString('-secret', $stored);
        self::assertStringNotContainsString('_token', $stored);
        self::assertStringNotContainsString('e2e_', $stored);
        $page->goto(Environment::app('/organizations/new'));
        ProviderLogin::signIn($page, $user);
        $this->expect($page->locator('#organization_name'))->toHaveValue('Secret Garden');
        $this->told($page, self::INCOMPLETE);
    }

    /**
     * The values are 16 minutes old when the user signs in. A page without a login drops them before that, and an error
     * page says nothing about a form.
     */
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function testOldValuesAreGone(bool $pageWithoutLogin, bool $errorPageFirst): void
    {
        $user = $this->newUser('Robin Example');
        [$page] = $this->signUp($user);
        $this->enterOrganization($page);
        $page->goto(Environment::app('/_components'));
        $page->evaluate('() => { const kept = JSON.parse(sessionStorage.getItem("gm-kept-forms")); kept.keptAt -= 16 * 60 * 1000; sessionStorage.setItem("gm-kept-forms", JSON.stringify(kept)); }');
        if ($pageWithoutLogin) {
            $page->reload();
            $page->waitForFunction('() => !sessionStorage.getItem("gm-kept-forms").includes("Secret Garden")');
        }
        $path = '/organizations/new';
        if ($errorPageFirst) {
            $path .= '/e2e-unknown';
            $this->moveKeptFormsTo($page, $path);
        }

        $page->goto(Environment::app($path));
        ProviderLogin::signIn($page, $user);
        if ($errorPageFirst) {
            $this->expect($this->testId($page, 'error-page'))->toBeVisible();
            $this->moveKeptFormsTo($page, '/organizations/new');
            $page->goto(Environment::app('/organizations/new'));
        }

        $this->told($page, self::INCOMPLETE);
        $this->expect($page->locator('#organization_name'))->toHaveValue('');
        self::assertNull($page->evaluate(self::STORED));
    }

    /**
     * The login ends on another page, as when another tab signs in meanwhile, or on an error page in place of the form.
     */
    #[TestWith(['/'])]
    #[TestWith(['/organizations/new/e2e-unknown'])]
    public function testAPageWithoutTheFormLeavesTheValuesForIt(string $path): void
    {
        $user = $this->newUser('Robin Example');
        [$page] = $this->signUp($user);
        $this->enterOrganization($page);
        $isErrorPage = '/' !== $path;
        if ($isErrorPage) {
            $this->moveKeptFormsTo($page, $path);
        }

        $page->goto(Environment::app($path));
        ProviderLogin::signIn($page, $user);
        $this->expect($this->testId($page, 'kept-forms'))->toHaveCount(1);
        $this->expect($this->testId($page, 'error-page'))->toHaveCount($isErrorPage ? 1 : 0);

        self::assertStringContainsString('Secret Garden', (string) json_encode($page->evaluate(self::STORED)));
        $this->expect($this->testId($page, 'toaster'))->not()->toContainText(self::INCOMPLETE);
        if ($isErrorPage) {
            $this->moveKeptFormsTo($page, '/organizations/new');
        }
        $page->goto(Environment::app('/organizations/new'));
        $this->told($page, self::RESTORED);
        $this->expect($page->locator('#organization_name'))->toHaveValue('Secret Garden');
    }

    public function testValuesThatWereSavedBeforeTheLoginExpiredDoNotComeBack(): void
    {
        [$page] = $this->signUp($this->newUser('Robin Example'));
        $this->open($page, '/organizations/new');
        $page->locator('#organization_name')->fill('Secret Garden');

        // The answer to a form that was accepted, whose redirect then met the expired login.
        $page->evaluate(<<<'JS'
            () => {
                const response = {status: 401, headers: new Headers({'Login-Required': '1'}), redirected: true, url: location.href};
                document.querySelector('[data-test="organization-form"]').dispatchEvent(new CustomEvent('turbo:before-fetch-response', {bubbles: true, cancelable: true, detail: {fetchResponse: {response}}}));
            }
            JS);

        PageMark::waitForFullLoad($page, '/organizations/new');
        $this->told($page, self::EXPIRED);
        $this->expect($page->locator('#organization_name'))->toHaveValue('');
        self::assertNull($page->evaluate(self::STORED));
    }

    /**
     * The user may stop at the provider, so the signed-out page never tells the other tabs.
     */
    public function testTheSignOutButtonForgetsTheValuesBeforeTheProvider(): void
    {
        [$page] = $this->signUp($this->newUser('Robin Example'));
        $page->evaluate('() => { sessionStorage.setItem("gm-kept-forms", "{}"); document.querySelector("#shell-sign-out").addEventListener("submit", (event) => event.preventDefault()); }');

        $this->testId($page, 'user-menu-trigger')->click();
        $this->testId($page, 'sign-out')->click();

        $page->waitForFunction('() => localStorage.getItem("gm-signed-out-at") !== null');
        self::assertNull($page->evaluate(self::STORED));
    }

    public function testALogoutForgetsTheValuesOfEveryTab(): void
    {
        $user = $this->newUser('Robin Example');
        [$page] = $this->signUp($user);
        $this->enterOrganization($page);
        $tab = $page->context()->newPage();
        $tab->goto(Environment::app('/'));
        $this->signIn($tab, $user);
        $this->signOut($tab);

        $page->goto(Environment::app('/organizations/new'));
        ProviderLogin::signIn($page, $user);
        $page->waitForURL(Environment::app('/organizations/new'));

        $page->waitForFunction('() => document.readyState === "complete" && sessionStorage.getItem("gm-kept-forms") === null');
        $this->expect($page->locator('#organization_name'))->toHaveValue('');
    }

    public function testAUserWhoOpensAnotherPageGivesTheValuesUp(): void
    {
        $user = $this->newUser('Robin Example');
        [$page, $tenant] = $this->signUp($user);
        $this->open($page, sprintf('/t/%s/groups/new', $tenant));
        $page->locator('#group_name')->fill('Pruners');
        ExpiredLogin::end($page, false);

        $page->evaluate(sprintf('() => { document.querySelector(\'a[href$="/t/%s/settings"]\').click(); }', $tenant));

        PageMark::waitForFullLoad($page, sprintf('/t/%s/settings', $tenant));
        $this->told($page, self::EXPIRED);
        self::assertNull($page->evaluate(self::STORED));
    }

    private function open(PageInterface $page, string $path): void
    {
        $page->goto(Environment::app($path));
        $page->waitForFunction('() => window.Turbo !== undefined && document.readyState === "complete"');
        PageMark::set($page);
    }

    /**
     * Fills in the name of a new organization, runs $script and submits after the login ended; $page ends on the
     * sign-in page of the provider.
     */
    private function enterOrganization(PageInterface $page, ?string $script = null): void
    {
        $this->open($page, '/organizations/new');
        $page->locator('#organization_name')->fill('Secret Garden');
        if (null !== $script) {
            $page->evaluate($script);
        }
        ExpiredLogin::end($page, false);
        ExpiredLogin::forgetProvider($page);
        $this->testId($page, 'organization-form')->locator('button[type="submit"]')->click();
        $this->expect(ProviderLogin::form($page))->toBeVisible();
    }

    /**
     * A script that loads a page of the tenant into a Turbo Frame, which needs a login.
     */
    private static function loadFrame(string $tenant): string
    {
        return sprintf('() => { const frame = document.createElement("turbo-frame"); frame.id = "e2e"; frame.src = "/t/%s/settings"; document.body.append(frame); }', $tenant);
    }

    private function moveKeptFormsTo(PageInterface $page, string $path): void
    {
        $page->goto(Environment::app('/_components'));
        $page->evaluate('(path) => { const kept = JSON.parse(sessionStorage.getItem("gm-kept-forms")); kept.page = path; sessionStorage.setItem("gm-kept-forms", JSON.stringify(kept)); }', $path);
    }

    private function signInAgain(PageInterface $page, User $user, string $path): void
    {
        ProviderLogin::signIn($page, $user);
        PageMark::waitForFullLoad($page, $path);
    }

    private function told(PageInterface $page, string $text): void
    {
        $this->expect($this->testId($page, 'toaster')->locator('[data-slot="toast-viewport"]'))->toContainText($text);
    }
}
