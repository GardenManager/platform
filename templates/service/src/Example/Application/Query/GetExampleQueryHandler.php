<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Example\Application\Query;

use GardenManager\Skeleton\Example\Application\View\ExampleView;
use GardenManager\Skeleton\Example\Domain\Persistence\ExampleRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetExampleQueryHandler
{
    public function __construct(
        private ExampleRepository $examples,
    ) {}

    public function __invoke(GetExampleQuery $query): ExampleView
    {
        $example = $this->examples->get($query->tenantId, $query->exampleId);

        return new ExampleView($example->id(), $example->tenantId(), $example->name());
    }
}
