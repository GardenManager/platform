<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Example\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReportsRead;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Skeleton\Example\Application\Dto\CreateExampleInput;
use GardenManager\Skeleton\Example\Application\View\ExampleView;
use GardenManager\Skeleton\Example\Domain\Exception\ExampleNotFound;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Ulid;

#[ApiResource(
    shortName: 'Example',
    operations: [
        new Get(
            uriTemplate: '/tenants/{tenantId}/examples/{id}',
            uriVariables: ['tenantId', 'id'],
            requirements: ['tenantId' => Requirement::ULID, 'id' => Requirement::ULID],
            provider: ExampleProvider::class,
            extraProperties: ['problems' => [ExampleNotFound::class], 'audit' => new RouteAudit(AuditClassification::StandardRead, 'skeleton.example', id: 'id')],
        ),
        new Post(
            uriTemplate: '/tenants/{tenantId}/examples',
            uriVariables: ['tenantId'],
            requirements: ['tenantId' => Requirement::ULID],
            input: CreateExampleInput::class,
            processor: CreateExampleProcessor::class,
            extraProperties: ['audit' => AuditClassification::Write],
        ),
    ],
)]
final readonly class ExampleResource implements ReportsRead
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

    public function readIds(): array
    {
        return [Ulid::fromString($this->id)];
    }
}
