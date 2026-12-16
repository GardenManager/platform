<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Demo;

use GardenManager\Platform\ApiClient\ApiClient;
use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\DesignSystem\Application\Query\TableSource;
use GardenManager\Web\DesignSystem\Application\View\Column;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The harvests of the demo list API, an empty list, for the empty state of the component demo.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
#[AsTaggedItem('design_system.demo_harvests')]
final readonly class DemoHarvests implements TableSource
{
    public function __construct(
        #[Target('design_system.demo.client')]
        private HttpClientInterface $client,
    ) {}

    public function caption(): TranslatableInterface
    {
        return new TranslatableMessage('harvest.list.caption', domain: 'design_system');
    }

    public function columns(): array
    {
        return [
            new Column('plant', new TranslatableMessage('harvest.plant.label', domain: 'design_system'), sortable: true),
            new Column('harvestedOn', new TranslatableMessage('harvest.harvested_on.label', domain: 'design_system'), sortable: true),
        ];
    }

    public function defaultSort(): Sort
    {
        return new Sort('harvestedOn', descending: true);
    }

    public function page(Sort $sort, ?string $cursor, array $parameters): CursorPage
    {
        return new ApiClient($this->client)->page('v1/harvests', ['query' => array_filter(['sort' => $sort->value(), 'cursor' => $cursor], static fn(?string $value): bool => null !== $value)]);
    }
}
