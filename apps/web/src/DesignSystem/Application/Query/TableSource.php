<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Application\Query;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\DesignSystem\Application\View\Column;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The rows of a DesignSystem:DataTable, read page by page from a list API. Every implementation is collected without
 * configuration; a page names it by the index of its #[AsTaggedItem], <module>.<list> in snake_case, such as
 * design_system.demo_plants.
 */
#[AutoconfigureTag]
interface TableSource
{
    /**
     * The accessible name of the table, such as the title of its list.
     */
    public function caption(): TranslatableInterface;

    /**
     * @return non-empty-list<Column> in the order of the table
     */
    public function columns(): array;

    /**
     * The order of the first view, by a sortable column.
     */
    public function defaultSort(): Sort;

    /**
     * The page that $cursor names, or the first page without one, with the rows in the order of $sort, whose column
     * is sortable, of the list that $parameters select.
     *
     * @param array<string, string> $parameters what the page gave the table, such as its tenant or the filters of a
     *                                          form; the table keeps them across its re-renders
     *
     * @throws ApiException
     */
    public function page(Sort $sort, ?string $cursor, array $parameters): CursorPage;
}
