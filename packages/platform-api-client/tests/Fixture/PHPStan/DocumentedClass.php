<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Tests\Fixture\PHPStan;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Platform\ApiClient\Exception\ApiValidationFailed;

#[HandlesApiFailures(reason: 'Maps the violations to the fields of a form.')]
final class DocumentedClass
{
    public function call(callable $call): void
    {
        try {
            $call();
        } catch (ApiValidationFailed) {
        }
    }
}
