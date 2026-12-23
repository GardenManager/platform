<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Example\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use GardenManager\Skeleton\Example\Application\Dto\CreateExampleInput;
use GardenManager\Skeleton\Example\Application\View\ExampleView;
use GardenManager\Skeleton\Example\Domain\Exception\ExampleNotFound;
use Symfony\Component\Routing\Requirement\Requirement;

#[ApiResource(
    shortName: 'Example',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/examples/{id}',
            uriVariables: ['tenantId', 'id'],
            requirements: ['tenantId' => Requirement::ULID, 'id' => Requirement::ULID],
            provider: ExampleProvider::class,
            extraProperties: ['problems' => [ExampleNotFound::class]],
        ),
        new Post(
            uriTemplate: '/tenants/{tenantId}/examples',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            input: CreateExampleInput::class,
            processor: CreateExampleProcessor::class,
        ),
    ],
)]
final readonly class ExampleResource
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
    ) {}

    public static function fromView(ExampleView $view): self
    {
        return new self((string) $view->id, (string) $view->tenantId, $view->name);
    }
}
