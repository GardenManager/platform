<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use Symfony\Component\Uid\Ulid;
use Temporal\Activity;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

/**
 * The activities of the workflow next to it, mounted over those of the worker.
 */
#[ActivityInterface(prefix: 'hello.')]
final readonly class HelloActivity
{
    #[ActivityMethod(name: 'first')]
    public function first(Ulid $id): Ulid
    {
        if ('versioned' === getenv('HELLO_CODE') && 1 === Activity::getInfo()->attempt) {
            sleep(3);
        }

        return $id;
    }

    #[ActivityMethod(name: 'second')]
    public function second(Ulid $id): Ulid
    {
        return $id;
    }
}
