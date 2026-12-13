<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture;

use GardenManager\Platform\Observability\Log\PrincipalIdSource;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The principal that the header X-Principal-Id of the main request names, as an authenticated request would carry it.
 */
final readonly class HeaderPrincipalId implements PrincipalIdSource
{
    public const string HEADER = 'X-Principal-Id';

    public function __construct(
        private RequestStack $requests,
    ) {}

    public function principalId(): ?string
    {
        return $this->requests->getMainRequest()?->headers->get(self::HEADER);
    }
}
