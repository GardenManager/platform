<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\SessionTokens;
use GardenManager\Web\Identity\Application\Query\IdentityApi;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Throwable;

/**
 * Renews the session at identity after the response of a request that refreshed the tokens, so that the name, the email
 * and the groups of the claim follow the provider during a session. A failure is a warning: the next refresh renews it
 * again.
 */
#[AsEventListener]
final readonly class RenewUserAfterRefresh
{
    public function __construct(
        private IdentityApi $identity,
        private RequestStack $requests,
        private LoggerInterface $logger,
    ) {}

    #[HandlesApiFailures(reason: 'The response is sent and the login stands; the next refresh renews the session again.')]
    public function __invoke(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        if (true !== $request->attributes->get(SessionTokens::REFRESHED)) {
            return;
        }
        // The kernel took the request off the stack, where the access token source finds its session.
        $this->requests->push($request);
        try {
            $this->identity->renewSession();
        } catch (Throwable $exception) {
            $this->logger->warning('identity did not renew the session after the tokens were refreshed: {message}', ['message' => $exception->getMessage()]);
        } finally {
            $this->requests->pop();
        }
    }
}
