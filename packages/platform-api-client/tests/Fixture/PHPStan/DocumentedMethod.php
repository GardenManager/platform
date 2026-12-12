<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Tests\Fixture\PHPStan;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Platform\ApiClient\Exception\ApiException;
use Throwable;

final class DocumentedMethod
{
    private const string REASON = 'Shows the refusal as an error of the form.';

    #[HandlesApiFailures(reason: 'Undoes the login and throws again.')]
    public function named(callable $call): void
    {
        try {
            $call();
        } catch (Throwable) {
        }
    }

    #[HandlesApiFailures(self::REASON)]
    public function constant(callable $call): callable
    {
        return static function () use ($call): void {
            try {
                $call();
            } catch (ApiException) {
            }
        };
    }

    #[HandlesApiFailures(reason: ' ')]
    public function blank(callable $call): void
    {
        try {
            $call();
        } catch (ApiException) {
        }
    }

    public function undocumented(callable $call): void
    {
        try {
            $call();
        } catch (ApiException) {
        }
    }
}
