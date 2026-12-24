<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

/**
 * Why a callback of the provider ended without a login. These are the only labels of the metric of LoginMetrics.
 */
enum LoginFailureReason: string
{
    /** The callback names no login that its session started, such as a reloaded one or one without a session. */
    case UnknownState = 'unknown-state';
    /** The provider answered the login with an error or without what the exchange needs, or its discovery failed. */
    case ProviderError = 'provider-error';
    /** The exchange of the code failed, or what it gave is not valid: the tokens, the keys or the claims of the user. */
    case CodeExchange = 'code-exchange';
    /** The login hook of identity failed. */
    case LoginHook = 'login-hook';
    /** web itself failed, such as without Valkey. */
    case InternalError = 'internal-error';
}
