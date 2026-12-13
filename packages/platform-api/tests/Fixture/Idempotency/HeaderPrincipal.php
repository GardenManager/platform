<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture\Idempotency;

use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authentication\Token\PreAuthenticatedToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Authenticates a request as the principal its X-Principal header names, as a firewall would.
 */
final readonly class HeaderPrincipal
{
    public const string HEADER = 'X-Principal';

    public function __construct(
        private TokenStorageInterface $tokens,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        $principal = $event->getRequest()->headers->get(self::HEADER);
        $this->tokens->setToken(null === $principal ? null : new PreAuthenticatedToken(new InMemoryUser($principal, null), 'test'));
    }
}
