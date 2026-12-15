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
 * The plants of the demo list API, for the table of the component demo.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
#[AsTaggedItem('design_system.demo_plants')]
final readonly class DemoPlants implements TableSource
{
    public function __construct(
        #[Target('design_system.demo.client')]
        private HttpClientInterface $client,
    ) {}

    public function caption(): TranslatableInterface
    {
        return new TranslatableMessage('plant.list.caption', domain: 'design_system');
    }

    public function columns(): array
    {
        return [
            new Column('name', new TranslatableMessage('plant.name.label', domain: 'design_system'), sortable: true),
            new Column('zone', new TranslatableMessage('plant.zone.label', domain: 'design_system')),
            new Column('plantedOn', new TranslatableMessage('plant.planted_on.label', domain: 'design_system'), sortable: true),
        ];
    }

    public function defaultSort(): Sort
    {
        return new Sort('name');
    }

    /**
     * The plants of one zone when the page gives the parameter zone.
     */
    public function page(Sort $sort, ?string $cursor, array $parameters): CursorPage
    {
        $query = ['sort' => $sort->value(), 'zone' => $parameters['zone'] ?? null, 'cursor' => $cursor];

        return new ApiClient($this->client)->page('v1/plants', ['query' => array_filter($query, static fn(?string $value): bool => null !== $value)]);
    }
}
