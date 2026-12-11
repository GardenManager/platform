<?php

declare(strict_types=1);

namespace GardenManager\Web\Shell\Application\Query;

use GardenManager\Web\Shell\Application\View\NavigationEntry;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Adds the entries of a module to the sidebar navigation. Every implementation is collected without configuration.
 */
#[AutoconfigureTag]
interface NavigationContributor
{
    /**
     * @return iterable<NavigationEntry>
     */
    public function entries(): iterable;
}
