<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Tests\Fixture\PHPStan;

use InvalidArgumentException;
use JsonException;
use LogicException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class OtherCatches
{
    public function call(callable $call): void
    {
        try {
            $call();
        } catch (InvalidArgumentException|JsonException|LogicException|TransportExceptionInterface) {
        }
    }
}
