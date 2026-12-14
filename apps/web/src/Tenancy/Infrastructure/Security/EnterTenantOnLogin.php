<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Security;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\Authentication\Application\Query\LoginReturn;
use GardenManager\Web\Tenancy\Application\Query\TenancyApi;
use GardenManager\Web\Tenancy\Infrastructure\Http\MemberTenants;
use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Uid\Ulid;

/**
 * Picks the tenant a login enters when it would land on the landing page: in a self sign-up cell, a user without a
 * tenant signs up and enters the new tenant; any other user enters the last-used tenant while it is one of theirs and
 * active, and else stays on the landing page, which lists their tenants. A login that returns to the landing page
 * because it was asked for, as the target of /login or after a restart of the login on it, stays there. A failed call
 * of identity leaves the login on the landing page.
 */
#[AsEventListener(priority: self::PRIORITY)]
final readonly class EnterTenantOnLogin
{
    /** After the login hook of StartSessionOnLogin (-32). */
    public const int PRIORITY = -48;

    public function __construct(
        private TenancyApi $api,
        private LoginReturn $returns,
        private MemberTenants $tenants,
        private LastUsedTenant $lastUsed,
        private UrlGeneratorInterface $urls,
        private LoggerInterface $logger,
        #[Autowire(param: 'tenancy.self_signup')]
        private bool $selfSignUp,
    ) {}

    #[HandlesApiFailures(reason: 'A login whose tenant cannot be picked still succeeds and lands on the landing page.')]
    public function __invoke(LoginSuccessEvent $event): void
    {
        $response = $event->getResponse();
        if (!$response instanceof RedirectResponse) {
            return;
        }
        $requested = $this->returns->wasRequested($event->getRequest(), $response->getTargetUrl());
        if (!$this->isLanding($response->getTargetUrl())) {
            return;
        }

        try {
            $tenantId = $this->tenantToEnter($event->getUser()->getUserIdentifier(), $requested);
        } catch (ApiException $exception) {
            $this->logger->notice('The login stays on the landing page: {message}', ['message' => $exception->getMessage()]);

            return;
        }
        if (null !== $tenantId) {
            $event->setResponse(new RedirectResponse($this->urls->generate('home_tenant', ['tenant' => (string) $tenantId])));
        }
    }

    /**
     * @throws ApiException
     */
    private function tenantToEnter(string $principalId, bool $requested): ?Ulid
    {
        if ($this->selfSignUp && [] === $this->api->myTenants()->items) {
            $this->api->signUp();
            $tenant = $this->api->myTenants()->items[0] ?? null;
            if (null !== $tenant) {
                $this->lastUsed->remember($principalId, $tenant->id);
            }

            return $tenant?->id;
        }

        $last = $requested ? null : $this->lastUsed->of($principalId);
        if (null === $last) {
            return null;
        }
        $tenant = $this->tenants->find($last);
        if (null === $tenant || !$tenant->isActive()) {
            $this->lastUsed->forget($principalId, $last);

            return null;
        }

        return $tenant->id;
    }

    private function isLanding(string $url): bool
    {
        $landing = $this->urls->generate('home_landing');

        return $landing === $url || $this->urls->generate('home_landing', referenceType: UrlGeneratorInterface::ABSOLUTE_URL) === $url;
    }
}
