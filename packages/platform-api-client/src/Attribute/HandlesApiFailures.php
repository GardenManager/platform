<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Attribute;

use Attribute;
use InvalidArgumentException;

/**
 * Marks a class or method that catches the failures of service API calls, which only the error handling of an
 * application presents otherwise. The rule platformApiClient.apiFailureCatch of extension.neon requires it, with a
 * constant reason, on every catch that would catch an ApiException.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class HandlesApiFailures
{
    public function __construct(
        public string $reason,
    ) {
        if ('' === trim($reason)) {
            throw new InvalidArgumentException('HandlesApiFailures needs a reason.');
        }
    }
}
