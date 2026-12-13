<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture\Dbal;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Override;

final class FailingRollBackConnection extends AbstractConnectionMiddleware
{
    #[Override]
    public function rollBack(): void
    {
        throw new class ('The rollback failed.') extends AbstractException {};
    }
}
