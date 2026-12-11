<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use RuntimeException;
use Throwable;

/**
 * The login hook of identity failed, so the login was undone. The failure of the call is the previous exception.
 */
final class LoginHookFailed extends RuntimeException
{
    public function __construct(Throwable $previous)
    {
        parent::__construct('The login hook of identity failed; the login is undone.', 0, $previous);
    }
}
