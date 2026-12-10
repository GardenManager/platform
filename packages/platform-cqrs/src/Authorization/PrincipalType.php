<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

enum PrincipalType: string
{
    case User = 'user';
    case Service = 'service';
}
