<?php

declare(strict_types=1);

namespace GardenManager\Web\Shell\Application\View;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * An entry of the sidebar navigation, which a module contributes through a NavigationContributor.
 */
final readonly class NavigationEntry
{
    /**
     * @param string                          $icon                a UX Icons name in assets/icons, such as lucide:house
     * @param int                             $order               entries are shown by ascending order
     * @param array<string, string|int>       $routeParameters
     * @param list<non-empty-string>          $activeRoutePrefixes the entry is also active on every route whose name starts with one of these
     */
    public function __construct(
        public TranslatableInterface $label,
        public string $route,
        public string $icon,
        public int $order = 0,
        public array $routeParameters = [],
        public array $activeRoutePrefixes = [],
    ) {}

    /**
     * Whether the page of $route belongs to this entry.
     */
    public function isActiveFor(?string $route): bool
    {
        if (null === $route) {
            return false;
        }

        return $route === $this->route
            || array_any($this->activeRoutePrefixes, static fn(string $prefix): bool => str_starts_with($route, $prefix));
    }
}
