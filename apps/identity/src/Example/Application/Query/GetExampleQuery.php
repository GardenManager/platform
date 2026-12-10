<?php

declare(strict_types=1);

namespace GardenManager\Identity\Example\Application\Query;

use GardenManager\Identity\Example\Application\View\ExampleView;
use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Query;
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
