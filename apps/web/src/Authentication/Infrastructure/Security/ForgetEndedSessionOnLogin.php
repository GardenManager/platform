<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Oidc\OidcEndedSessions;
use Throwable;

/**
 * Lets a login at a session of the provider forget that this session ended. A provider may announce the end at a logout
 * of web and keep the session, as when the browser leaves before its flow ends it; the next login has the same `sid`,
 * and web would refuse it at every request and start another one. When it cannot be forgotten the login fails, before
 * its tokens are stored and identity records it.
 */
#[AsEventListener(priority: self::PRIORITY)]
final readonly class ForgetEndedSessionOnLogin
{
    /** Before StoreTokensOnLogin (-16). */
    public const int PRIORITY = -8;

    private OidcEndedSessions $forgotten;

    public function __construct(
        EndedSessionPool $pool,
        private TokenStorageInterface $tokenStorage,
    ) {
        // An entry that expired already deletes the earlier one, whose key only OidcEndedSessions knows.
        $this->forgotten = new OidcEndedSessions($pool, LoginEntryPoint::FIREWALL, -1);
    }

    #[HandlesApiFailures(reason: 'Undoes the login when the ended session cannot be forgotten, for any reason, and throws the failure again.')]
    public function __invoke(LoginSuccessEvent $event): void
    {
        $token = $event->getAuthenticatedToken();
        $sid = $token->hasAttribute('oidc_sid') ? $token->getAttribute('oidc_sid') : null;
        if (!is_string($sid) || '' === $sid) {
            return;
        }

        try {
            $this->forgotten->record($sid);
        } catch (Throwable $exception) {
            $this->tokenStorage->setToken(null);

            throw $exception;
        }
    }
}
