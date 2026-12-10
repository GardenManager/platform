<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Oidc;

/**
 * The values of OIDC_ACCESS_TOKEN_HANDLER: the Symfony access token handler that validates a token.
 */
enum AccessTokenHandlerType: string
{
    /** A JWT, verified through discovery and the JWKS of the provider. */
    case Oidc = 'oidc';

    /** An opaque token, sent to the userinfo endpoint of the provider; neither the issuer nor the audience is checked. */
    case OidcUserInfo = 'oidc_user_info';
}
