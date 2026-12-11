<?php

declare(strict_types=1);

namespace GardenManager\Web\Home\Infrastructure\Navigation;

use GardenManager\Web\Shell\Application\Query\NavigationContributor;
use GardenManager\Web\Shell\Application\View\NavigationEntry;
use Symfony\Component\Translation\TranslatableMessage;

final readonly class HomeNavigation implements NavigationContributor
{
    public function entries(): iterable
    {
        yield new NavigationEntry(new TranslatableMessage('navigation.landing', domain: 'home'), 'home_landing', 'lucide:house', order: 0, activeRoutePrefixes: ['home_']);
    }
}
