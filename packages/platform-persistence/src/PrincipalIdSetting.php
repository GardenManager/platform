<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence;

use GardenManager\Platform\Observability\Log\PrincipalIdSource;

/**
 * app.principal_id: the principal id of the authenticated user, a UUID, or '' when nothing is authenticated. A policy
 * that shows the rows of a user outside a tenant reads it.
 */
final readonly class PrincipalIdSetting implements TransactionSetting
{
    public const string NAME = 'app.principal_id';

    public function __construct(
        private ?PrincipalIdSource $principal = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function value(): string
    {
        return $this->principal?->principalId() ?? '';
    }
}
