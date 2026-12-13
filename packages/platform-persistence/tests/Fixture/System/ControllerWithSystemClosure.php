<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture\System;

use Closure;
use GardenManager\Platform\Persistence\System\SystemConnection;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\Response;

final readonly class ControllerWithSystemClosure
{
    /**
     * @param Closure(): SystemConnection $connection
     */
    public function __construct(
        #[AutowireServiceClosure(SystemConnection::class)]
        private Closure $connection,
    ) {}

    public function __invoke(): Response
    {
        return new Response(var_export(($this->connection)()->fetchOne('SELECT 1'), true));
    }
}
