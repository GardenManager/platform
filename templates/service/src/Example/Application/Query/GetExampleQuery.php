<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Example\Application\Query;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
use GardenManager\Skeleton\Example\Application\View\ExampleView;
use Symfony\Component\Uid\Ulid;

/**
 * @implements Query<ExampleView>
 */
#[RequiresPermission('can_view_examples')]
final readonly class GetExampleQuery implements Query
{
    public function __construct(
        public Principal $principal,
        public Ulid $tenantId,
        public Ulid $exampleId,
    ) {}
}
