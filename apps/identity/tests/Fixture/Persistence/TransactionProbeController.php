<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Persistence;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Probes the tenant transaction of a request from inside it. Test environment only.
 */
#[RouteAudit(AuditClassification::NotAudited, reason: 'A probe of the checks.')]
final readonly class TransactionProbeController
{
    private const string SETTINGS = "SELECT current_setting('app.tenant_id', true) AS tenant, current_setting('transaction_read_only') AS read_only, pg_backend_pid() AS backend";

    public function __construct(
        private Connection $connection,
        private TenantTransaction $transaction,
    ) {}

    /**
     * The settings of the transaction and the backend that serves it.
     */
    #[Route('/v1/tenants/{tenantId}/transaction-probe', name: 'test_transaction_probe', methods: ['GET', 'POST'])]
    public function settings(): JsonResponse
    {
        $settings = $this->connection->fetchAssociative(self::SETTINGS);

        return new JsonResponse(['open' => $this->transaction->isOpen()] + (false === $settings ? [] : $settings));
    }

    #[Route('/v1/transaction-probe', name: 'test_transaction_probe_tenant_less', methods: ['GET', 'POST'])]
    #[TenantLess(reason: 'The transaction probe of a tenant-less route.')]
    public function tenantLessSettings(): JsonResponse
    {
        return $this->settings();
    }

    /**
     * Writes the record of the principal in the query, in a GET request too.
     */
    #[Route('/v1/tenants/{tenantId}/transaction-probe/write', name: 'test_transaction_probe_write', methods: ['GET', 'POST'])]
    public function write(Request $request): JsonResponse
    {
        $now = new \DateTimeImmutable()->format(DATE_ATOM);
        $this->connection->insert('app_user', ['principal_id' => Uuid::fromString($request->query->getString('principal'))->toRfc4122(), 'created_at' => $now, 'updated_at' => $now]);

        return new JsonResponse(['written' => true]);
    }

    /**
     * Writes the record of the principal in the query, then fails.
     */
    #[Route('/v1/tenants/{tenantId}/transaction-probe/failure', name: 'test_transaction_probe_failure', methods: ['POST'])]
    public function failure(Request $request): JsonResponse
    {
        $this->write($request);

        throw new RuntimeException('The transaction probe failed after writing.');
    }
}
