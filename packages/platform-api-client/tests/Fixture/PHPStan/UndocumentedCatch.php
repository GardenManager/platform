<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Tests\Fixture\PHPStan;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Platform\ApiClient\Exception\ApiNotFound;
use JsonException;
use RuntimeException;
use Throwable;

final class UndocumentedCatch
{
    public function notFound(callable $call): void
    {
        try {
            $call();
        } catch (ApiNotFound) {
        }
    }

    public function runtime(callable $call): void
    {
        try {
            $call();
        } catch (RuntimeException) {
        }
    }

    public function throwable(callable $call): void
    {
        try {
            $call();
        } catch (Throwable) {
        }
    }

    public function multiple(callable $call): void
    {
        try {
            $call();
        } catch (JsonException|ApiException) {
        }
    }

    public function inAClosure(): callable
    {
        return static function (callable $call): void {
            try {
                $call();
            } catch (ApiException) {
            }
        };
    }
}
