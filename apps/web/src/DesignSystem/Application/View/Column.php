<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Application\View;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A column of DesignSystem:DataTable: the member of a row it shows, its header and whether the list sorts by it.
 */
final readonly class Column
{
    /**
     * @param non-empty-string $name the member of the JSON object of a row, and the sort key the API knows it by
     */
    public function __construct(
        public string $name,
        public TranslatableInterface $label,
        public bool $sortable = false,
    ) {}
}
