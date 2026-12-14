<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Fixture\Outbox;

use GardenManager\Platform\Cqrs\Authorization\DevelopmentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Messaging\Outbox\RepresentedUser;
use Symfony\Component\Uid\UuidV5;

final readonly class SampleRepresentation implements RepresentedUser
{
    public function forService(Principal $service): ?UuidV5
    {
        return $service->equals(Principal::service('delegate')) ? new UuidV5(DevelopmentPrincipal::ID) : null;
    }
}
