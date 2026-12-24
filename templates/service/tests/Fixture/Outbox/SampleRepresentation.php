<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Fixture\Outbox;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Messaging\Outbox\RepresentedUser;
use Symfony\Component\Uid\UuidV5;

final readonly class SampleRepresentation implements RepresentedUser
{
    public const string USER = '6d3b1c1e-2f4a-5b6c-8d7e-9f0a1b2c3d4e';

    public function forService(Principal $service): ?UuidV5
    {
        return $service->equals(Principal::service('delegate')) ? new UuidV5(self::USER) : null;
    }
}
