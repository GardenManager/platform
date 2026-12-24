<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Tenancy;

use GardenManager\E2e\Arrival;
use GardenManager\E2e\BrowserTestCase;
use GardenManager\E2e\Environment;
use GardenManager\E2e\Invitations;
use GardenManager\E2e\NewUser;
use GardenManager\E2e\ProviderTokens;
use GardenManager\E2e\Span;
use GardenManager\E2e\Trace;
use GardenManager\E2e\Traces;
use GardenManager\E2e\TracesUnavailable;
use Playwright\Page\PageInterface;

/**
 * A new user of the self sign-up cell of development, who signs up at the first login, and the tenants they create.
 */
abstract class TenancyTestCase extends BrowserTestCase
{
    /** The path of a tenant's home page, with the ULID of the tenant. */
    protected const string TENANT_HOME = '#^/t/([0-9A-HJKMNP-TV-Z]{26})$#';

    /**
     * Signs $user in on a new page, which ends on the home page of the personal tenant of the sign-up; returns the
     * page and the id of the tenant.
     *
     * @return array{PageInterface, string}
     */
    protected function signUp(NewUser $user): array
    {
        $page = $this->newPage();
        $page->goto(Environment::app());
        $this->signIn($page, $user);
        $page->waitForURL(Environment::app('/t/**'));

        return [$page, $this->tenantOf($page)];
    }

    /**
     * Creates an organization through the form of web, starting at the tenant switcher; returns the path of the form of
     * its first tenant, which $page ends on.
     */
    protected function createOrganization(PageInterface $page, string $organization): string
    {
        $this->testId($page, 'tenant-switcher-trigger')->click();
        $this->testId($page, 'tenant-switcher-create')->click();
        $page->waitForURL(Environment::app('/organizations/new'));
        $page->locator('#organization_name')->fill($organization);
        $this->testId($page, 'organization-form')->locator('button[type="submit"]')->click();
        $page->waitForURL(Environment::app('/organizations/*/tenants/new'));

        return (string) parse_url($page->url(), PHP_URL_PATH);
    }

    /**
     * Creates an organization and its first tenant through the forms of web, starting at the tenant switcher; returns
     * the id of the tenant, whose home page $page ends on.
     */
    protected function createTenant(PageInterface $page, string $organization, string $tenant): string
    {
        $this->createOrganization($page, $organization);
        $page->locator('#tenant_name')->fill($tenant);
        $this->testId($page, 'tenant-form')->locator('button[type="submit"]')->click();
        $page->waitForURL(Environment::app('/t/**'));
        $this->expect($this->testId($page, 'tenant-name'))->toHaveExactText($tenant);

        return $this->tenantOf($page);
    }

    /**
     * Invites an address of nobody to the tenant as the signed-in user of $inviter and returns the link of the email.
     */
    protected function invite(PageInterface $inviter, string $tenant): string
    {
        $email = self::address();
        Invitations::send(ProviderTokens::accessToken($inviter), $tenant, $email);

        return Invitations::linkTo($email);
    }

    /**
     * Joins the tenant of the invitation that $page shows.
     */
    protected function accept(PageInterface $page): void
    {
        $this->testId($page, 'invitation-form')->locator('button[type="submit"]')->click();
    }

    /**
     * Reloads $page until the table of the audit log shows at least $count entries, within the arrival bound.
     */
    protected function entries(PageInterface $page, int $count): void
    {
        $attempt = 0;
        Arrival::await(
            static function () use ($page, $count, &$attempt): ?true {
                if ($attempt++ > 0) {
                    $page->reload();
                }

                return $page->locator('[data-entry-id]')->count() >= $count ? true : null;
            },
            static fn(int $seconds): string => sprintf('The audit log of %s shows %d of %d entries after %d s.', $page->url(), $page->locator('[data-entry-id]')->count(), $count, $seconds),
        );
    }

    protected function toast(PageInterface $page, string $text): void
    {
        $this->expect($this->testId($page, 'toaster')->locator('[data-slot="toast"]')->last())->toContainText($text);
    }

    protected static function address(): string
    {
        return sprintf('invited-%s@example.com', bin2hex(random_bytes(8)));
    }

    protected function tenantOf(PageInterface $page): string
    {
        $path = (string) parse_url($page->url(), PHP_URL_PATH);
        self::assertMatchesRegularExpression(self::TENANT_HOME, $path);

        return substr($path, 3);
    }

    /**
     * The path of the request of web that started the trace.
     */
    protected function requestOfWeb(string $traceId): string
    {
        $request = Arrival::await(
            static function () use ($traceId): ?Span {
                try {
                    $trace = Traces::find($traceId);
                } catch (TracesUnavailable) {
                    return null;
                }

                return $trace instanceof Trace ? array_find($trace->spans('web', 'server'), static fn(Span $span): bool => null === $span->parentId) : null;
            },
            static fn(int $seconds): string => sprintf('The trace %s shows no request of web after %d s.', $traceId, $seconds),
        );

        return (string) parse_url((string) $request->tag('url.full'), PHP_URL_PATH);
    }
}
