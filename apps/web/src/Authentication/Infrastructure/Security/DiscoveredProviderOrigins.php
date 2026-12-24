<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Web\Authentication\Application\Query\ProviderOrigins;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The origins of the authorization and the end-session endpoint that discovery announces. Every page asks for them, so
 * the answer is cached, also that of a failed discovery, for a shorter time: the origin of the issuer.
 */
final readonly class DiscoveredProviderOrigins implements ProviderOrigins
{
    public const int LIFETIME = 3600;
    public const int LIFETIME_AFTER_FAILURE = 60;

    private const string KEY = 'authentication.provider_origins.';
    private const array ENDPOINTS = ['authorization_endpoint', 'end_session_endpoint'];

    public function __construct(
        #[Autowire(service: 'security.authenticator.oidc_login.discovery.' . LoginEntryPoint::FIREWALL)]
        private OidcDiscovery $discovery,
        private CacheInterface $cache,
        private LoggerInterface $logger,
        #[Autowire(env: 'OIDC_ISSUER')]
        private string $issuer,
        #[Autowire(env: 'OIDC_DISCOVERY_URL')]
        private string $discoveryUrl,
    ) {}

    public function all(): array
    {
        return $this->cache->get(self::KEY . hash('xxh128', $this->issuer . ' ' . $this->discoveryUrl), function (ItemInterface $item): array {
            try {
                $configuration = $this->discovery->getConfiguration();
            } catch (AuthenticationException $exception) {
                $this->logger->warning('Discovery does not tell the origins of the provider, so the policy of the pages allows that of the issuer only: {message}', ['message' => $exception->getMessage()]);
                $item->expiresAfter(self::LIFETIME_AFTER_FAILURE);

                return self::origins([$this->issuer]);
            }
            $item->expiresAfter(self::LIFETIME);

            return self::origins(array_map(static fn(string $endpoint): mixed => $configuration[$endpoint] ?? null, self::ENDPOINTS));
        });
    }

    /**
     * @param list<mixed> $urls
     *
     * @return list<string>
     */
    private static function origins(array $urls): array
    {
        $origins = [];
        foreach ($urls as $url) {
            // The match keeps out whatever could end a directive of the policy.
            if (is_string($url) && 1 === preg_match('~^https?://(?:[a-z0-9.-]+|\[[0-9a-f:.]+])(?::\d+)?(?=[/?#]|$)~iD', $url, $origin)) {
                $origins[] = strtolower($origin[0]);
            }
        }

        return array_values(array_unique($origins));
    }
}
