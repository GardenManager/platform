<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Application\Query;

/**
 * The origins of the provider to which web sends the browser, for a login and for a logout.
 */
interface ProviderOrigins
{
    /**
     * @return list<string> each as `https://host` with the port when it has one
     */
    public function all(): array;
}
