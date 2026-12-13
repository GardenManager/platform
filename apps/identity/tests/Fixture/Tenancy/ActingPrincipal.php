<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Uid\Uuid;

/**
 * The principal that the security token of a kernel test names, as an authenticated request would, until forgotten:
 * app.principal_id of the transactions that begin meanwhile.
 */
final class ActingPrincipal
{
    public static function is(ContainerInterface $container, Uuid $principalId): void
    {
        self::tokens($container)->setToken(new UsernamePasswordToken(new InMemoryUser($principalId->toRfc4122(), null), 'api'));
    }

    public static function forget(ContainerInterface $container): void
    {
        self::tokens($container)->setToken(null);
    }

    private static function tokens(ContainerInterface $container): TokenStorageInterface
    {
        $tokens = $container->get('security.untracked_token_storage');
        Assert::assertInstanceOf(TokenStorageInterface::class, $tokens);

        return $tokens;
    }
}
