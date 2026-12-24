<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Fixture\Read;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\ReadReport;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Audit\Tests\Fixture\Entity\Garden;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Uid\Ulid;

/**
 * Reads of a tenant, as a custom controller answers them.
 */
final readonly class BedsController
{
    public const string DATA = 'the data of a bed';

    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $entityManager,
    ) {}

    #[RouteAudit(AuditClassification::SensitiveRead, 'garden.bed', filters: ['shed'])]
    public function list(Request $request): Response
    {
        $beds = array_map(static fn(): Ulid => new Ulid(), range(1, $request->query->getInt('count', 1)));
        new ReadReport($beds, $request->query->all())->reportFor($request);

        return new JsonResponse(['data' => self::DATA, 'beds' => $beds]);
    }

    #[RouteAudit(AuditClassification::SensitiveRead, 'garden.bed', id: 'bed')]
    public function show(Request $request, string $bed): Response
    {
        new ReadReport([Ulid::fromString($bed)])->reportFor($request);
        // A mistake of the read, which must not commit with its record.
        $this->entityManager->persist(new Garden(new Ulid(), 'Left by the read'));

        return new JsonResponse(['data' => self::DATA]);
    }

    #[RouteAudit(AuditClassification::SensitiveRead, 'garden.bed')]
    public function stream(Request $request): Response
    {
        new ReadReport([new Ulid()])->reportFor($request);

        return new StreamedResponse(static function (): void {
            echo self::DATA;
        });
    }

    #[RouteAudit(AuditClassification::SensitiveRead, 'garden.bed')]
    public function silent(): Response
    {
        return new JsonResponse(['data' => self::DATA]);
    }

    #[RouteAudit(AuditClassification::StandardRead, 'garden.bed')]
    public function standard(Request $request): Response
    {
        new ReadReport([new Ulid()], $request->query->all())->reportFor($request);

        return new JsonResponse(['data' => self::DATA, 'readOnly' => $this->connection->fetchOne("SELECT current_setting('transaction_read_only')")]);
    }

    #[RouteAudit(AuditClassification::StandardRead, 'garden.bed')]
    public function silentStandard(): Response
    {
        return new JsonResponse(['data' => self::DATA]);
    }

    #[RouteAudit(AuditClassification::SensitiveRead, 'garden.bed')]
    public function failing(Request $request): Response
    {
        new ReadReport([new Ulid()])->reportFor($request);

        return new JsonResponse(['data' => 'none'], Response::HTTP_NOT_FOUND);
    }

    #[TenantLess(reason: 'The nurseries belong to the cell.')]
    #[RouteAudit(AuditClassification::SensitiveRead, 'garden.nursery')]
    public function nurseries(Request $request): Response
    {
        new ReadReport([new Ulid()], $request->query->all())->reportFor($request);

        return new JsonResponse(['data' => self::DATA]);
    }

    #[TenantLess(reason: 'A read outside every tenant.')]
    #[RouteAudit(AuditClassification::StandardRead, 'garden.bed')]
    public function outside(Request $request): Response
    {
        new ReadReport([new Ulid()])->reportFor($request);

        return new JsonResponse(['data' => self::DATA]);
    }
}
