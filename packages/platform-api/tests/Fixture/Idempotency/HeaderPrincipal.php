<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture\Idempotency;

use GardenManager\Platform\Api\Idempotency\KeyOwner;
use LogicException;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The principal that the X-Principal header of the request names.
 */
final readonly class HeaderPrincipal implements KeyOwner
{
    public const string HEADER = 'X-Principal';

    public function __construct(
        private RequestStack $requests,
    ) {}

    public function owner(): string
    {
        $principal = $this->requests->getMainRequest()?->headers->get(self::HEADER) ?? '';

        return '' === $principal ? throw new LogicException('The request has no principal.') : $principal;
    }
}
