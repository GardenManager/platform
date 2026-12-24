<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Oidc;

use InvalidArgumentException;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;

/**
 * The OIDC settings of ADR-020 that a service API reads from the environment.
 */
final readonly class OidcSettings
{
    private const string DISCOVERY_DOCUMENT = '.well-known/openid-configuration';
    private const string SERVICE_NAME = '/^[a-z][a-z0-9-]*$/D';

    /**
     * @param non-empty-string                 $discoveryUrl the URL of the discovery document
     * @param non-empty-string                 $issuer       the expected "iss", exactly as the tokens carry it
     * @param non-empty-list<non-empty-string> $audiences    the client ids that "aud" has to name and "azp" has to be
     * @param non-empty-string                 $subjectClaim the claim the principal id is derived from
     * @param array<string, non-empty-string>  $serviceClients the names of the services by the client ids whose tokens name them
     */
    private function __construct(
        public string $discoveryUrl,
        public string $issuer,
        public array $audiences,
        public string $subjectClaim,
        public AccessTokenHandlerType $accessTokenHandler,
        public array $serviceClients,
    ) {}

    /**
     * @param string $audiences      a comma-separated list
     * @param string $serviceClients a comma-separated list of <client id>=<service name>, or nothing to accept no service
     *
     * @throws InvalidArgumentException when a setting is missing or malformed
     */
    public static function fromEnvironment(
        string $discoveryUrl,
        string $issuer,
        string $audiences,
        string $subjectClaim,
        string $accessTokenHandler,
        string $serviceClients = '',
    ): self {
        $url = '' === $discoveryUrl ? false : parse_url($discoveryUrl);
        if ('' === $discoveryUrl || !is_array($url) || !isset($url['scheme'], $url['host'])
            || !str_ends_with($url['path'] ?? '', '/' . self::DISCOVERY_DOCUMENT) || isset($url['query']) || isset($url['fragment'])) {
            throw new InvalidArgumentException(sprintf(
                'OIDC_DISCOVERY_URL "%s" is not the URL of a discovery document, ending in /%s.',
                $discoveryUrl,
                self::DISCOVERY_DOCUMENT,
            ));
        }
        if (!OidcDiscovery::isSecureUrl($discoveryUrl)) {
            throw new InvalidArgumentException(sprintf('OIDC_DISCOVERY_URL "%s" uses neither HTTPS nor a loopback host.', $discoveryUrl));
        }
        if ('' === $issuer) {
            throw new InvalidArgumentException('OIDC_ISSUER is empty.');
        }
        $accepted = array_values(array_filter(array_map(trim(...), explode(',', $audiences)), static fn(string $audience): bool => '' !== $audience));
        if ([] === $accepted) {
            throw new InvalidArgumentException('OIDC_AUDIENCES names no client id.');
        }
        if ('' === $subjectClaim) {
            throw new InvalidArgumentException('OIDC_SUBJECT_CLAIM is empty.');
        }
        $handler = AccessTokenHandlerType::tryFrom($accessTokenHandler) ?? throw new InvalidArgumentException(sprintf(
            'OIDC_ACCESS_TOKEN_HANDLER "%s" is none of %s.',
            $accessTokenHandler,
            implode(', ', array_map(static fn(AccessTokenHandlerType $type): string => $type->value, AccessTokenHandlerType::cases())),
        ));

        return new self($discoveryUrl, $issuer, $accepted, $subjectClaim, $handler, self::services($serviceClients, $accepted));
    }

    /**
     * @param list<string> $audiences the client ids whose tokens name a user
     *
     * @return array<string, non-empty-string>
     */
    private static function services(string $serviceClients, array $audiences): array
    {
        $services = [];
        foreach (array_filter(array_map(trim(...), explode(',', $serviceClients)), static fn(string $entry): bool => '' !== $entry) as $entry) {
            // The name has no "=", so a client id may have one.
            $separator = (int) strrpos($entry, '=');
            $clientId = trim(substr($entry, 0, $separator));
            $service = trim(substr($entry, $separator + 1));
            if ('' === $clientId || '' === $service || 1 !== preg_match(self::SERVICE_NAME, $service)) {
                throw new InvalidArgumentException(sprintf('OIDC_SERVICE_CLIENTS has "%s", which is not <client id>=<service name>.', $entry));
            }
            if (isset($services[$clientId])) {
                throw new InvalidArgumentException(sprintf('OIDC_SERVICE_CLIENTS names the client "%s" twice.', $clientId));
            }
            if (in_array($clientId, $audiences, true)) {
                throw new InvalidArgumentException(sprintf('The client "%s" is in OIDC_AUDIENCES and in OIDC_SERVICE_CLIENTS; its tokens name either users or a service.', $clientId));
            }
            $services[$clientId] = $service;
        }

        return $services;
    }

    /**
     * The discovery URL without the document, ending in a slash: the base URI the Symfony handlers resolve it against.
     */
    public function discoveryBaseUri(): string
    {
        return substr($this->discoveryUrl, 0, -strlen(self::DISCOVERY_DOCUMENT));
    }
}
