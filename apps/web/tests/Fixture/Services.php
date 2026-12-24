<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Fixture;

/**
 * Typed access to the services of the test container, for a KernelTestCase.
 */
trait Services
{
    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
