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

    /**
     * @param non-empty-string                 $discoveryUrl the URL of the discovery document
     * @param non-empty-string                 $issuer       the expected "iss", exactly as the tokens carry it
     * @param non-empty-list<non-empty-string> $audiences    the client ids that "aud" has to name and "azp" has to be
     * @param non-empty-string                 $subjectClaim the claim the principal id is derived from
     */
    private function __construct(
        public string $discoveryUrl,
        public string $issuer,
        public array $audiences,
        public string $subjectClaim,
        public AccessTokenHandlerType $accessTokenHandler,
    ) {}

    /**
     * @param string $audiences a comma-separated list
     *
     * @throws InvalidArgumentException when a setting is missing or malformed
     */
    public static function fromEnvironment(
        string $discoveryUrl,
        string $issuer,
        string $audiences,
        string $subjectClaim,
        string $accessTokenHandler,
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

        return new self($discoveryUrl, $issuer, $accepted, $subjectClaim, $handler);
    }

    /**
     * The discovery URL without the document, ending in a slash: the base URI the Symfony handlers resolve it against.
     */
    public function discoveryBaseUri(): string
    {
        return substr($this->discoveryUrl, 0, -strlen(self::DISCOVERY_DOCUMENT));
    }
}
