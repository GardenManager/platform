<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\OpenApi;

use GardenManager\Platform\Cqrs\Tests\Fixture\Message\CountProbesQuery;

/**
 * Names its message as a provider does.
 */
final readonly class CountProbesProvider
{
    /** @var list<class-string> */
    public const array MESSAGES = [CountProbesQuery::class];
}
