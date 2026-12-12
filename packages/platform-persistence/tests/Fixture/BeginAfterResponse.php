<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Begins a transaction after the commit of the request transaction, on the route ROUTE only.
 */
final readonly class BeginAfterResponse
{
    public const string ROUTE = 'begin_after_response';
    public const int PRIORITY = -4096;

    public function __construct(
        private Connection $connection,
    ) {}

    public function __invoke(ResponseEvent $event): void
    {
        if (self::ROUTE === $event->getRequest()->attributes->get('_route')) {
            $this->connection->beginTransaction();
        }
    }
}
