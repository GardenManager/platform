<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Access;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\PermissionDenied;
use GardenManager\Platform\Cqrs\Exception\Unauthenticated;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\Exception\TenantAccessRevoked;
use GardenManager\Platform\Tenancy\TenantContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * Records a request of a tenant that was denied as audit.access.denied.v1 of the tenant, in a transaction of its own
 * after the transaction of the request rolled back: a refusal of the membership gate, the denial of the permission a
 * command or a query declares, and the denial of a voter whose exception names the permission and the object. The
 * audit log records the denials of a principal up to the limits of DenialLimit per minute, in a tenant and in every
 * tenant, and counts the rest. A denial on a tenant-less route is not recorded, as the audit log holds the entries of a
 * tenant only. The changes the denied request left in the entity manager are cleared first, so that none of them
 * commits with the record. A failure to record is logged and leaves the answer to the request as it is.
 */
final readonly class DeniedAccessRecorder
{
    /**
     * After RequestTransaction rolled back, before ProblemDetailsListener answers a problem at 8 and the firewall turns a
     * denial of a voter into a response at 1.
     */
    public const int PRIORITY = 16;

    /**
     * The membership gate checks the tenant itself.
     */
    private const string GATE_OBJECT = 'tenant';

    public function __construct(
        private TenantContext $tenants,
        private CurrentPrincipal $principal,
        private TenantTransaction $transaction,
        private CommandBus $commands,
        private DenialLimit $limit,
        private DenialMetrics $metrics,
        private ManagerRegistry $doctrine,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(ExceptionEvent $event): void
    {
        $tenantId = $this->tenants->current();
        $route = $event->getRequest()->attributes->get('_route');
        if (!$event->isMainRequest() || null === $tenantId || !is_string($route) || '' === $route) {
            return;
        }
        $command = $this->commandOf($event->getThrowable(), $tenantId, $route);
        if (null === $command) {
            return;
        }
        if (!$this->admits($command)) {
            $this->metrics->denied(DenialMetrics::SUPPRESSED);

            return;
        }
        try {
            $this->forgetTheChangesOfTheRequest();
            $this->transaction->run(function () use ($command): void {
                $this->commands->dispatch($command);
            });
        } catch (Throwable $failure) {
            $this->metrics->denied(DenialMetrics::FAILED);
            $this->logger->error('The audit log could not record that {principal} was denied {permission} on {object}.', [
                'exception' => $failure,
                'principal' => (string) $command->principal,
                'permission' => $command->permission,
                'object' => (string) $command->object,
            ]);

            return;
        }
        $this->metrics->denied(DenialMetrics::RECORDED);
    }

    private function commandOf(Throwable $exception, Ulid $tenantId, string $route): ?RecordDeniedAccessCommand
    {
        if ($exception instanceof PermissionDenied) {
            return new RecordDeniedAccessCommand($exception->principal, $tenantId, $exception->permission, $exception->object, DeniedBy::Permission, $route, $exception->messageClass);
        }
        if ($exception instanceof TenantAccessRevoked) {
            $principal = $this->current();

            return null === $principal ? null : new RecordDeniedAccessCommand(
                $principal,
                $tenantId,
                $exception->permission,
                new ObjectReference(self::GATE_OBJECT, $exception->tenantId),
                DeniedBy::MembershipGate,
                $route,
                null,
            );
        }
        if ($exception instanceof AccessDeniedException) {
            return $this->ofVoter($exception, $tenantId, $route);
        }

        return null;
    }

    /**
     * A denial of the voter names one permission and its object, as denyAccessUnlessGranted() and #[IsGranted] do.
     */
    private function ofVoter(AccessDeniedException $exception, Ulid $tenantId, string $route): ?RecordDeniedAccessCommand
    {
        $attributes = $exception->getAttributes();
        $permission = 1 === count($attributes) ? reset($attributes) : null;
        $object = $exception->getSubject();
        if (!is_string($permission) || !$object instanceof ObjectReference) {
            return null;
        }
        $principal = $this->current();

        return null === $principal ? null : new RecordDeniedAccessCommand($principal, $tenantId, $permission, $object, DeniedBy::Voter, $route, null);
    }

    private function current(): ?Principal
    {
        try {
            return $this->principal->get();
        } catch (Unauthenticated) {
            return null;
        }
    }

    private function admits(RecordDeniedAccessCommand $command): bool
    {
        try {
            $count = $this->limit->count($command->principal, $command->tenantId);
        } catch (Throwable $failure) {
            $this->logger->warning('Valkey did not count the denial of {principal}; the audit log records it without the limit.', [
                'exception' => $failure,
                'principal' => (string) $command->principal,
            ]);

            return true;
        }
        if (DenialLimit::TENANT_LIMIT + 1 === $count->inTenant) {
            $this->logger->warning('{principal} was denied more than {limit} requests of the tenant in a minute; the audit log records no more of them in this minute.', [
                'principal' => (string) $command->principal,
                'limit' => DenialLimit::TENANT_LIMIT,
            ]);
        }
        if (DenialLimit::PRINCIPAL_LIMIT + 1 === $count->inEveryTenant) {
            $this->logger->warning('{principal} was denied more than {limit} requests in a minute; the audit log records no more of them in this minute.', [
                'principal' => (string) $command->principal,
                'limit' => DenialLimit::PRINCIPAL_LIMIT,
            ]);
        }

        return $count->isWithinTheLimits();
    }

    /**
     * Clears the entity manager, or replaces it once a failure closed it, as kernel.reset of DoctrineBundle does.
     */
    private function forgetTheChangesOfTheRequest(): void
    {
        $manager = $this->doctrine->getManager();
        if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
            $this->doctrine->resetManager();

            return;
        }
        $manager->clear();
    }
}
