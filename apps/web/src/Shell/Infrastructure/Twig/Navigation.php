<?php

declare(strict_types=1);

namespace GardenManager\Web\Shell\Infrastructure\Twig;

use GardenManager\Web\Shell\Application\Query\NavigationContributor;
use GardenManager\Web\Shell\Application\View\NavigationEntry;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Twig\Attribute\AsTwigFunction;

/**
 * The sidebar navigation: the entries of every NavigationContributor, by ascending order.
 */
final readonly class Navigation
{
    /**
     * @param iterable<NavigationContributor> $contributors
     */
    public function __construct(
        #[AutowireIterator(NavigationContributor::class)]
        private iterable $contributors,
    ) {}

    /**
     * @return list<NavigationEntry>
     */
    #[AsTwigFunction('shell_navigation')]
    public function entries(): array
    {
        $entries = [];
        foreach ($this->contributors as $contributor) {
            foreach ($contributor->entries() as $entry) {
                $entries[] = $entry;
            }
        }
        usort($entries, static fn(NavigationEntry $a, NavigationEntry $b): int => $a->order <=> $b->order);

        return $entries;
    }
}
