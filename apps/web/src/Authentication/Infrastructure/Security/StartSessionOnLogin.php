<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Identity\Application\Query\IdentityApi;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Throwable;

/**
 * Calls the login hook of identity with the access token that StoreTokensOnLogin has just stored. When the call
 * fails, it empties the token storage, which leaves the session without a login, deletes the stored tokens and
 * throws LoginHookFailed.
 */
#[AsEventListener(priority: self::PRIORITY)]
final readonly class StartSessionOnLogin
{
    /** Below StoreTokensOnLogin. */
    public const int PRIORITY = -32;

    public function __construct(
        private IdentityApi $identity,
        private TokenStore $store,
        private TokenStorageInterface $tokenStorage,
    ) {}

    #[HandlesApiFailures(reason: 'Undoes the login when the login hook fails, for any reason, and throws LoginHookFailed.')]
    public function __invoke(LoginSuccessEvent $event): void
    {
        try {
            $this->identity->startSession();
        } catch (Throwable $exception) {
            $this->tokenStorage->setToken(null);
            $this->store->delete($event->getRequest()->getSession()->getId());

            throw new LoginHookFailed($exception);
        }
    }
}
