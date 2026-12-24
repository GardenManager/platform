<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use OpenTelemetry\API\Globals;

/**
 * The callbacks of the provider that ended without a login, by reason.
 */
final readonly class LoginMetrics
{
    public const string FAILURES = 'login.failures';

    public function failed(LoginFailureReason $reason): void
    {
        Globals::meterProvider()->getMeter('garden-manager/web')
            ->createCounter(self::FAILURES, '{login}', 'Callbacks of the provider that ended without a login')
            ->add(1, ['reason' => $reason->value]);
    }
}
