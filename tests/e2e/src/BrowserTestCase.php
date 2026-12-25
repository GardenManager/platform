<?php

declare(strict_types=1);

namespace GardenManager\E2e;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PostCondition;
use PHPUnit\Framework\TestCase;
use Playwright\Assertions\Failure\AssertionException;
use Playwright\Locator\LocatorInterface;
use Playwright\Page\PageInterface;
use Playwright\Testing\Expect;
use Playwright\Testing\ExpectDecorator;
use Playwright\Testing\ExpectInterface;

/**
 * A test in a real browser at the stack. Every page is a browser context of its own, traced and recorded; when the
 * test does not pass, each page leaves its screenshot, HTML, console log, trace and video in
 * E2E_ARTIFACTS/<class>/<test>[-<page>], and the files the test kept with keepOnFailure() go to
 * E2E_ARTIFACTS/<class>/<test>.
 *
 * A user signs in once per run, through the provider's sign-in page; later pages of that user start with the cookies
 * of that login. newUser() creates a user of the provider for one test, which is deleted after it.
 */
abstract class BrowserTestCase extends TestCase
{
    /** @var array<string, string> the storage state files of this run's logins, by username */
    private static array $logins = [];

    /** @var list<Recording> */
    private array $recordings = [];

    /** @var list<NewUser> */
    private array $newUsers = [];

    /** @var array<string, string> the content of each file kept for a failure, by name */
    private array $kept = [];

    /** @var list<string> */
    private array $expectedViolations = [];

    private bool $passed = false;

    #[Before]
    final protected function startBrowserTest(): void
    {
        $this->passed = false;
        $this->expectedViolations = [];
        $this->registerFailureType(AssertionException::class);
    }

    /**
     * Runs only when the test method returned without a failure.
     */
    #[PostCondition]
    final protected function markBrowserTestPassed(): void
    {
        $violations = array_merge(...array_map(static fn(Recording $recording): array => $recording->policyViolations(), $this->recordings));
        foreach ($this->expectedViolations as $expected) {
            self::assertNotSame([], array_filter($violations, static fn(string $violation): bool => str_contains($violation, $expected)), sprintf('the policy of web refused no "%s"', $expected));
        }
        self::assertSame([], array_values(array_filter(
            $violations,
            fn(string $violation): bool => !array_any($this->expectedViolations, static fn(string $expected): bool => str_contains($violation, $expected)),
        )), 'the pages of the test violate the Content Security Policy of web');
        $this->passed = true;
    }

    #[After]
    final protected function finishBrowserTest(): void
    {
        $recordings = $this->recordings;
        $this->recordings = [];
        foreach ($recordings as $index => $recording) {
            $recording->finish($this->passed ? null : $this->artifacts($index));
        }
        $kept = $this->kept;
        $this->kept = [];
        if (!$this->passed && [] !== $kept) {
            $directory = $this->artifacts(0);
            if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
                throw new \RuntimeException(sprintf('cannot create %s', $directory));
            }
            foreach ($kept as $name => $content) {
                file_put_contents($directory . '/' . $name, $content);
            }
        }
        $users = $this->newUsers;
        $this->newUsers = [];
        foreach ($users as $user) {
            ProviderUsers::delete($user);
        }
    }

    /**
     * Keeps $content as the file $name among the artifacts of the test if it does not pass; a later call with the same
     * name replaces it.
     */
    protected function keepOnFailure(string $name, string $content): void
    {
        if (1 !== preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $name)) {
            throw new \InvalidArgumentException(sprintf('%s is no file name', $name));
        }
        $this->kept[$name] = $content;
    }

    /**
     * A new user of the provider without a tenant, whose email is verified unless $verified is false, deleted at the
     * provider after the test.
     */
    protected function newUser(string $displayName, bool $verified = true): NewUser
    {
        $user = ProviderUsers::create($displayName, $verified);
        $this->newUsers[] = $user;

        return $user;
    }

    /**
     * Every test fails when one of its pages violates the Content Security Policy of web, but for the violations whose
     * console message holds $part, of which there must be one.
     */
    final protected function expectPolicyViolation(string $part): void
    {
        $this->expectedViolations[] = $part;
    }

    /**
     * Another tab of the session of $page: a page in a new browser context with the cookies $page has now.
     */
    protected function newTabOf(PageInterface $page): PageInterface
    {
        $file = sprintf('%s/e2e/tabs/%s.json', sys_get_temp_dir(), bin2hex(random_bytes(8)));
        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0o700, true) && !is_dir(dirname($file))) {
            throw new \RuntimeException(sprintf('cannot create %s', dirname($file)));
        }
        $page->context()->storageState($file);

        return $this->record(['storageState' => $file]);
    }

    /**
     * A page in a new browser context: signed in as $user with this run's login, signing in first if the run has
     * none yet, or without any cookie.
     */
    protected function newPage(?User $user = null): PageInterface
    {
        if (null === $user) {
            return $this->record();
        }
        $login = self::$logins[$user->username()] ?? null;
        if (null !== $login) {
            return $this->record(['storageState' => $login]);
        }
        $page = $this->record();
        $page->goto(Environment::app());
        $this->signIn($page, $user);
        // The page that waits for the tenant of the first login of the stack enters it by itself.
        $page->waitForFunction('() => !/^\/tenants\/[^/]+\/pending$/.test(location.pathname)');

        return $page;
    }

    /**
     * Signs $user in on the provider's sign-in page that $page was sent to, waits for web, and keeps the cookies of
     * the login for the next newPage() of $user.
     */
    protected function signIn(PageInterface $page, User $user): void
    {
        ProviderLogin::signIn($page, $user);
        $page->waitForURL(Environment::app('/**'));
        $file = sprintf('%s/e2e/logins/%s.json', sys_get_temp_dir(), $user->username());
        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0o700, true) && !is_dir(dirname($file))) {
            throw new \RuntimeException(sprintf('cannot create %s', dirname($file)));
        }
        $page->context()->storageState($file);
        self::$logins[$user->username()] = $file;
    }

    /**
     * Logs out through the user menu and the provider and waits for the signed-out page.
     */
    protected function signOut(PageInterface $page): void
    {
        $this->testId($page, 'user-menu-trigger')->click();
        $this->testId($page, 'sign-out')->click();
        $page->waitForURL(Environment::app('/signed-out**'));
    }

    /**
     * The elements below $scope that the templates of web mark with data-test="$id". Playwright PHP's getByTestId()
     * always reads data-testid.
     */
    protected function testId(LocatorInterface|PageInterface $scope, string $id): LocatorInterface
    {
        return $scope->locator(sprintf('[data-test="%s"]', $id));
    }

    /**
     * Web-first assertions on a locator or a page, which retry until they hold or time out.
     */
    protected function expect(LocatorInterface|PageInterface $subject): ExpectInterface
    {
        return new ExpectDecorator(new Expect($subject), $this);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function record(array $options = []): PageInterface
    {
        $recording = Recording::start(sprintf('%s::%s', static::class, $this->testName()), $options);
        $this->recordings[] = $recording;

        return $recording->page;
    }

    private function artifacts(int $page): string
    {
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $this->testName()) ?? 'test';
        $class = new \ReflectionClass($this)->getShortName();

        return sprintf('%s/%s/%s%s', Environment::artifacts(), $class, trim($name, '_'), 0 === $page ? '' : '-' . ($page + 1));
    }

    private function testName(): string
    {
        return $this->nameWithDataSet(); // @phpstan-ignore method.internal (PHPUnit names the running test only internally)
    }
}
