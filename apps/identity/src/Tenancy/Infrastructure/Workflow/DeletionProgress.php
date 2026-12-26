<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Workflow;

/**
 * What a step that removes the data of a tenant left: more of it, nothing, or everything to the run that took its place.
 */
enum DeletionProgress: string
{
    case More = 'more';
    case Done = 'done';
    case Replaced = 'replaced';
}
