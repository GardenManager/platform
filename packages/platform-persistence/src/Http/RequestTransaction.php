<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Http;

use GardenManager\Platform\Persistence\TenantTransaction;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;

/**
 * The tenant transaction of every main request: it begins once the tenant is resolved, read-only for a safe method
 * such as GET unless WritableReads names its route, commits with the response and rolls back on an exception. A route listed without a transaction, such
 * as the liveness check, gets none, so any statement it runs is refused.
 */
final readonly class RequestTransaction
{
    /**
     * After TenantResolver, which listens at 7.
     */
    public const int BEGIN_PRIORITY = 6;
    /**
     * Before the listeners that render the failure.
     */
    public const int ROLLBACK_PRIORITY = 2048;
    /**
     * After the other listeners of the response.
     */
    public const int COMMIT_PRIORITY = -2048;

    /**
     * @param array<string, string> $routesWithoutTransaction reasons by route name
     */
    public function __construct(
        private TenantTransaction $transaction,
        private array $routesWithoutTransaction,
        private LoggerInterface $logger,
        private ?WritableReads $writableReads = null,
    ) {}

    public function begin(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        if (is_string($route) && array_key_exists($route, $this->routesWithoutTransaction)) {
            return;
        }
        $writable = is_string($route) && true === $this->writableReads?->includes($route);
        $this->transaction->begin(readOnly: $request->isMethodSafe() && !$writable);
    }

    public function commit(ResponseEvent $event): void
    {
        if ($event->isMainRequest() && $this->transaction->isOpen()) {
            $this->transaction->commit();
        }
    }

    public function rollBack(ExceptionEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->transaction->rollBack();
        }
    }

    public function end(TerminateEvent $event): void
    {
        if ($this->transaction->rollBack()) {
            $this->logger->warning('A transaction was left open on the tenant connection after the response; it was rolled back.');
        }
    }
}
