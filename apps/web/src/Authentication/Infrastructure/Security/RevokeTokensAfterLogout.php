<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcClientInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Revokes the refresh token of a logout at the provider (RFC 7009) once the response is sent, since a provider may keep
 * it valid after its own session ended. Without a revocation endpoint, or when the provider does not take it, the token
 * stays valid there until it expires, but nobody holds it any more.
 */
#[AsEventListener]
final class RevokeTokensAfterLogout implements ResetInterface
{
    private ?string $refreshToken = null;

    public function __construct(
        #[Autowire(service: 'security.authenticator.oidc_login.client.' . LoginEntryPoint::FIREWALL)]
        private readonly OidcClientInterface $client,
        private readonly LoggerInterface $logger,
    ) {}

    public function schedule(#[SensitiveParameter] string $refreshToken): void
    {
        $this->refreshToken = $refreshToken;
    }

    public function __invoke(TerminateEvent $event): void
    {
        $refreshToken = $this->refreshToken;
        $this->refreshToken = null;
        if (null === $refreshToken) {
            return;
        }

        // The message of an HTTP exception may quote the answer of the provider.
        try {
            $status = $this->client->request('revocation_endpoint', ['token' => $refreshToken, 'token_type_hint' => 'refresh_token'])->getStatusCode();
            if (200 !== $status) {
                $this->logger->warning('The provider did not revoke the refresh token of a logout: it answered with status {status}.', ['status' => $status]);
            }
        } catch (AuthenticationException) {
            $this->logger->notice('Discovery gives no revocation endpoint, so the refresh token of a logout stays valid at the provider.');
        } catch (ExceptionInterface) {
            $this->logger->warning('The provider did not revoke the refresh token of a logout: it did not answer.');
        }
    }

    public function reset(): void
    {
        $this->refreshToken = null;
    }
}
