<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Outbox;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use Symfony\Component\Uid\UuidV5;

interface RepresentedUser
{
    public function forService(Principal $service): ?UuidV5;
}
