<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture\Idempotency;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * The transaction of each main request, at the priorities of platform-persistence's.
 */
final readonly class RequestTransaction
{
    public function __construct(
        private Connection $connection,
    ) {}

    public function begin(RequestEvent $event): void
    {
        if ($event->isMainRequest() && 'unprotected' !== $event->getRequest()->attributes->get('_route')) {
            $this->connection->beginTransaction();
        }
    }

    public function commit(ResponseEvent $event): void
    {
        if ($event->isMainRequest() && $this->connection->isTransactionActive()) {
            $this->connection->commit();
        }
    }

    public function rollBack(ExceptionEvent $event): void
    {
        if ($event->isMainRequest() && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
    }
}
