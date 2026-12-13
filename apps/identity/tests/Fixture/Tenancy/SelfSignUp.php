<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use GardenManager\Platform\Security\PrincipalIdFactory;
use PHPUnit\Framework\Assert;
use Symfony\Component\Uid\Uuid;

/**
 * The SELF_SIGNUP of the kernels a test boots after the call, true as in .env.test until tearDown() restores it, and
 * the principal ids of subjects.
 */
trait SelfSignUp
{
    protected function tearDown(): void
    {
        self::selfSignUp(true);
        parent::tearDown();
    }

    private static function selfSignUp(bool $on): void
    {
        $_ENV['SELF_SIGNUP'] = $_SERVER['SELF_SIGNUP'] = $on ? 'true' : 'false';
    }

    private static function principalIdOf(string $subject): Uuid
    {
        $cellNamespace = $_SERVER['CELL_NAMESPACE'] ?? null;
        Assert::assertIsString($cellNamespace);

        return new PrincipalIdFactory($cellNamespace)->fromSubject($subject);
    }
}
