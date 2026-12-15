<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Twig;

use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\DesignSystem\Application\Query\TableSource;
use GardenManager\Web\DesignSystem\Application\View\Column;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use LogicException;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * A table of the rows of a TableSource, page by page: sortable headers, the previous and the next page by cursor, an
 * empty state and a skeleton while it loads. The sort and the cursor are in the URL of the page, so a reload shows the
 * same view; a change of the sort starts at the first page again. The parameters of the page reach the source with
 * every page. The template is components/DesignSystem/DataTable.html.twig.
 */
#[WorkerState(reason: 'Twig creates a separate, non-shared Live Component for each table.')]
abstract class CursorTable
{
    use DefaultActionTrait;

    /** The name of the TableSource. */
    #[LiveProp]
    public string $source = '';

    /** The order, a sortable column with a minus sign before it when descending; null for the default order. */
    #[LiveProp(writable: true, url: true)]
    public ?string $sort = null;

    /** The cursor of the page; null for the first page. */
    #[LiveProp(writable: true, url: true)]
    public ?string $cursor = null;

    /**
     * What the page gives the source, such as its tenant or the filters of a form, which a re-render cannot change.
     *
     * @var array<string, string>
     */
    #[LiveProp]
    public array $parameters = [];

    private ?CursorPage $page = null;

    public function __construct(
        #[AutowireLocator(TableSource::class)]
        private readonly ContainerInterface $sources,
        private readonly RequestStack $requests,
    ) {}

    /**
     * Forgets a sort of the URL that is no sortable column, and an empty cursor.
     */
    #[PostMount]
    public function normalize(): void
    {
        $sort = Sort::parse($this->sort);
        $this->sort = null !== $sort && $this->sortable($sort->column) ? $sort->value() : null;
        $this->cursor = '' === $this->cursor ? null : $this->cursor;
    }

    /**
     * Sorts by $column, the other way round when it is the current order, from the first page.
     */
    #[LiveAction]
    public function sortBy(#[LiveArg] string $column): void
    {
        if ('' === $column || !$this->sortable($column)) {
            return;
        }
        $this->sort = $this->order()->by($column)->value();
        $this->cursor = null;
        $this->page = null;
    }

    /**
     * Shows the page of $cursor, the first page for an empty one.
     */
    #[LiveAction]
    public function goTo(#[LiveArg] string $cursor): void
    {
        $this->cursor = '' === $cursor ? null : $cursor;
        $this->page = null;
    }

    public function tableSource(): TableSource
    {
        $source = $this->sources->has($this->source) ? $this->sources->get($this->source) : null;

        return $source instanceof TableSource ? $source : throw new LogicException(sprintf('No TableSource is named "%s".', $this->source));
    }

    /**
     * @return non-empty-list<Column>
     */
    public function columns(): array
    {
        return $this->tableSource()->columns();
    }

    /**
     * The order of the rows: the sort of the URL, or the default order of the source.
     */
    public function order(): Sort
    {
        $sort = Sort::parse($this->sort);

        return null !== $sort && $this->sortable($sort->column) ? $sort : $this->tableSource()->defaultSort();
    }

    public function page(): CursorPage
    {
        return $this->page ??= $this->tableSource()->page($this->order(), $this->cursor, $this->parameters);
    }

    /**
     * The query string of a link to this view in another order or on another page, for a browser without JavaScript:
     * the query of the page with another sort and cursor. A re-render reads the URL of the page from the header
     * X-Live-Url that the browser of LiveComponent sends.
     */
    public function query(?string $sort, ?string $cursor): string
    {
        $request = $this->requests->getMainRequest();
        $page = match (true) {
            null === $request => '',
            $request->attributes->has('_live_component') => $request->headers->get('X-Live-Url') ?? '',
            default => $request->getRequestUri(),
        };
        parse_str((string) parse_url($page, PHP_URL_QUERY), $query);

        return '?' . http_build_query([...$query, 'sort' => $sort, 'cursor' => $cursor]);
    }

    private function sortable(string $column): bool
    {
        return array_any($this->columns(), static fn(Column $candidate): bool => $candidate->sortable && $candidate->name === $column);
    }
}
