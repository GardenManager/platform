<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Demo;

use GardenManager\Platform\ApiClient\ApiClient;
use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\DesignSystem\Application\Query\TableSource;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The plants of DemoPlants, whose first page loads and every other page fails with an error of the API, for the error
 * demo.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
#[AsTaggedItem('design_system.demo_failing_plants')]
final readonly class DemoFailingPlants implements TableSource
{
    public function __construct(
        private DemoPlants $plants,
        #[Target('design_system.demo.client')]
        private HttpClientInterface $client,
    ) {}

    public function caption(): TranslatableInterface
    {
        return $this->plants->caption();
    }

    public function columns(): array
    {
        return $this->plants->columns();
    }

    public function defaultSort(): Sort
    {
        return $this->plants->defaultSort();
    }

    public function page(Sort $sort, ?string $cursor, array $parameters): CursorPage
    {
        return null === $cursor
            ? $this->plants->page($sort, null, $parameters)
            : new ApiClient($this->client)->page('v1/failures/server-error');
    }
}
