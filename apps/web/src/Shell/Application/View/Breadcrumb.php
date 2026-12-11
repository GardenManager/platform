<?php

declare(strict_types=1);

namespace GardenManager\Web\Shell\Application\View;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * An item of the breadcrumbs that a page passes to the shell layout as `breadcrumbs`; the last item is the page itself.
 */
final readonly class Breadcrumb
{
    public function __construct(
        public TranslatableInterface $label,
        public ?string $url = null,
    ) {}
}
