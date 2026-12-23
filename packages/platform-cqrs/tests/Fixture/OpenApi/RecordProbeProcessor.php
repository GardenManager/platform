<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture\OpenApi;

use GardenManager\Platform\Cqrs\Tests\Fixture\Message\CountProbesQuery as Count;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\RecordProbeCommand;
use LogicException;

/**
 * Names its messages as a processor does.
 */
final readonly class RecordProbeProcessor
{
    /** @var list<class-string> */
    public const array MESSAGES = [Count::class, RecordProbeCommand::class, LogicException::class];
}
