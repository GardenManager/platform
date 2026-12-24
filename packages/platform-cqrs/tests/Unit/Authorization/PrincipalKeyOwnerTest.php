<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Authorization;

use GardenManager\Platform\Cqrs\Authorization\AuthenticatedPrincipal;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Authorization\PrincipalKeyOwner;
use GardenManager\Platform\Cqrs\Exception\Unauthenticated;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

#[CoversClass(PrincipalKeyOwner::class)]
final class PrincipalKeyOwnerTest extends TestCase
{
    public function testTheKeysBelongToThePrincipalOfTheRequestWithItsKind(): void
    {
        $owner = new PrincipalKeyOwner(new class implements CurrentPrincipal {
            public function get(): Principal
            {
                return Principal::service('identity');
            }
        });

        self::assertSame('service:identity', $owner->owner());
    }

    public function testARequestThatNobodyAuthenticatedHasNoKeys(): void
    {
        $this->expectException(Unauthenticated::class);

        new PrincipalKeyOwner(new AuthenticatedPrincipal(new TokenStorage()))->owner();
    }
}
