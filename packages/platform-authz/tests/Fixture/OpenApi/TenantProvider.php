<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Fixture\OpenApi;

use GardenManager\Platform\Authz\Tests\Fixture\Message\ViewTenantQuery;

/**
 * Names a message that requires a permission as a provider does.
 */
final readonly class TenantProvider
{
    /** @var list<class-string> */
    public const array MESSAGES = [ViewTenantQuery::class];
}
