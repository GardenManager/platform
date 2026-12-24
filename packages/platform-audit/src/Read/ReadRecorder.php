<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Read;

use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReadReport;
use GardenManager\Platform\Api\Audit\RouteAuditTable;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Messaging\BestEffort\BestEffortPublisher;
use GardenManager\Platform\Messaging\Outbox\EncodedEvent;
use GardenManager\Platform\Messaging\Outbox\EventEncoder;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use GardenManager\Platform\Tenancy\TenantContext;
use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * Records every successful answer of a route classified as a read, once per request. A sensitive read is an outbox row
 * in the transaction of the request, before its commit and so before the first byte of the answer, a streamed one
 * included: when it cannot be written, the request fails and answers no data. A standard read is encoded with the
 * answer and sent to Kafka once the answer left; one that Kafka does not confirm in time is dropped and counted.
 */
final readonly class ReadRecorder
{
    /**
     * After the answer is final, before RequestTransaction commits at -2048.
     */
    public const int RESPONSE_PRIORITY = -1536;

    private const string EVENT = '_audit_standard_read';

    public function __construct(
        private RouteAuditTable $routes,
        private TenantRoutePrefix $prefix,
        private SensitiveReads $sensitive,
        private TenantTransaction $transaction,
        private TenantContext $tenants,
        private CurrentPrincipal $principal,
        private EventEncoder $encoder,
        private BestEffortPublisher $publisher,
        private ReadMetrics $metrics,
        private LoggerInterface $logger,
    ) {}

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        if (!$event->isMainRequest() || !$event->getResponse()->isSuccessful() || !is_string($route)) {
            return;
        }
        $classification = $this->routes->of($route)->classification;
        if (AuditClassification::SensitiveRead === $classification) {
            $this->recordSensitive($request, $route);
        } elseif (AuditClassification::StandardRead === $classification) {
            $this->encodeStandard($request, $route);
        }
    }

    public function onTerminate(TerminateEvent $event): void
    {
        $read = $event->getRequest()->attributes->get(self::EVENT);
        $event->getRequest()->attributes->remove(self::EVENT);
        if (!$read instanceof EncodedEvent || !$event->getResponse()->isSuccessful()) {
            return;
        }
        try {
            $delivered = $this->publisher->publish($read);
        } catch (Throwable $failure) {
            $this->logger->error('A standard read could not be sent to the audit log.', ['exception' => $failure]);
            $delivered = false;
        }
        $this->metrics->standardRead($delivered ? ReadMetrics::DELIVERED : ReadMetrics::DROPPED);
    }

    private function recordSensitive(Request $request, string $route): void
    {
        if ($this->sensitive->isRecorded()) {
            return;
        }
        if (!$this->transaction->isOpen()) {
            throw new LogicException(sprintf('The route "%s" has no request transaction, so its handler records its sensitive read with SensitiveReads.', $route));
        }
        $this->sensitive->record(self::report($request, $route));
    }

    private function encodeStandard(Request $request, string $route): void
    {
        $read = AuditedRead::of($request, $this->routes->of($route), self::report($request, $route), $this->prefix->variable);
        $tenantId = $this->tenants->tenantId();
        try {
            $event = $this->encoder->encode($this->principal->get(), $tenantId, AuditedRead::TYPE, new Ulid(), AuditedRead::VERSION, $read->data());
        } catch (Throwable $failure) {
            $this->logger->error('A standard read could not be encoded for the audit log.', ['exception' => $failure]);
            $this->metrics->standardRead(ReadMetrics::DROPPED);

            return;
        }
        $request->attributes->set(self::EVENT, $event);
    }

    private static function report(Request $request, string $route): ReadReport
    {
        return ReadReport::of($request) ?? throw new LogicException(sprintf('The route "%s" is classified as a read, but its answer reports nothing to the audit log.', $route));
    }
}
