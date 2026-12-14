<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

/**
 * Sets SELF_SIGNUP for the kernels a test creates after it; the cell of the tests is invite-only otherwise.
 */
trait SelfSignUp
{
    private static function selfSignUp(bool $on): void
    {
        $_ENV['SELF_SIGNUP'] = $_SERVER['SELF_SIGNUP'] = $on ? 'true' : 'false';
    }
}
