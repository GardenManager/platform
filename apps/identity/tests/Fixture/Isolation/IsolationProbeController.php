<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Isolation;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tenancy\Domain\Entity\Tenant;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Platform\Tenancy\TenantContext;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The probe of `make test-isolation`: reports from inside the tenant transaction of a request what the request can
 * see of the tenant data and what the worker and the database session served before, and tries to write the rows of
 * another tenant. Dev and test environments only.
 */
#[RouteAudit(AuditClassification::NotAudited, reason: 'A probe of the checks.')]
final readonly class IsolationProbeController
{
    /**
     * Session-level, so that it stays on the database session, also when a pooler hands it to another client.
     */
    private const string SESSION_MARK = 'isolation.previous';
    private const string UUID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/';
    /**
     * The ways the probe dies; one that does not end the request answers 409.
     */
    private const array DEATHS = ['exception', 'statement-timeout', 'connection-lost', 'timeout', 'exit'];

    public function __construct(
        private TenantContext $context,
        private Connection $connection,
        private EntityManagerInterface $entityManager,
        private Security $security,
        private WorkerMemory $memory,
    ) {}

    /**
     * Reads, in a GET request, or reads and writes, in a POST request; `other` names the tenant whose rows it must
     * never see or change.
     */
    #[Route('/v1/tenants/{tenantId}/isolation-probe', name: 'test_isolation_probe', methods: ['GET', 'POST'])]
    public function probe(Request $request): JsonResponse
    {
        $tenantId = $this->context->tenantId();
        $other = self::ulid($request->query->getString('other'));
        $identityMap = $this->identityMap();
        [$workerRequest, $workerPrevious] = $this->memory->serve($tenantId);

        $session = $this->row(
            'SELECT pg_backend_pid() AS backend, current_setting(?, true) AS previous, set_config(?, ?, false) AS mark',
            [self::SESSION_MARK, self::SESSION_MARK, sprintf('%s %s', $tenantId, $this->memory->worker)],
        );
        $previous = explode(' ', is_string($session['previous'] ?? null) ? $session['previous'] : '');
        $prepared = $this->connection->fetchOne('SELECT count(*) FROM pg_prepared_statements WHERE name <> ?', ['']);

        $answer = [
            'tenant' => $tenantId->toString(),
            'principal' => $this->principal(),
            'worker' => $this->memory->worker,
            'workerRequest' => $workerRequest,
            'workerPrevious' => $workerPrevious?->toString(),
            'backend' => $session['backend'] ?? null,
            'backendPrevious' => '' === $previous[0] ? null : $previous[0],
            'backendPreviousWorker' => $previous[1] ?? null,
            'ownName' => $this->connection->fetchOne('SELECT name FROM tenant WHERE tenant_id = ?', [$tenantId->toRfc4122()]),
            'identityMap' => $identityMap,
            'otherFound' => null !== $this->entityManager->find(Tenant::class, $other),
            'preparedStatements' => is_numeric($prepared) ? (int) $prepared : null,
        ] + $this->tenantData();
        if ($request->isMethodSafe()) {
            return new JsonResponse($answer);
        }

        $own = $this->entityManager->find(Tenant::class, $tenantId) ?? throw new RuntimeException('The tenant of the request is gone.');

        return new JsonResponse($answer + [
            'ownUpdated' => $this->connection->executeStatement('UPDATE tenant SET name = ? WHERE tenant_id = ?', [sprintf('%s %s %d', $tenantId, $this->memory->worker, $workerRequest), $tenantId->toRfc4122()]),
            'otherUpdated' => $this->connection->executeStatement('UPDATE tenant SET name = ? WHERE tenant_id = ?', [sprintf('%s wrote this', $tenantId), $other->toRfc4122()]),
            'otherInserted' => $this->insertTenant($other, $own->organizationId()),
        ]);
    }

    /**
     * What a request outside a tenant sees of the tenant data, which has to be the memberships of its own user, their
     * tenants and the tenants of the organizations its user administers only.
     */
    #[Route('/v1/isolation-probe', name: 'test_isolation_probe_tenant_less', methods: ['GET'])]
    #[TenantLess(reason: 'The isolation probe of a tenant-less route, which has to see only the tenant data of its own user.')]
    public function tenantLess(): JsonResponse
    {
        return new JsonResponse([
            'tenant' => $this->context->current()?->toString(),
            'principal' => $this->principal(),
            'identityMap' => $this->identityMap(),
        ] + $this->tenantData());
    }

    /**
     * Marks the tenant's own row as written by a doomed request, then dies the way `how` names before the request
     * transaction commits.
     */
    #[Route('/v1/tenants/{tenantId}/isolation-probe/die', name: 'test_isolation_probe_die', methods: ['POST'])]
    public function die(Request $request): JsonResponse
    {
        $tenantId = $this->context->tenantId();
        $how = $request->query->getString('how');
        if (!in_array($how, self::DEATHS, true)) {
            throw new BadRequestHttpException(sprintf('The isolation probe knows no way to die named "%s".', $how));
        }
        $this->connection->executeStatement('UPDATE tenant SET name = ? WHERE tenant_id = ?', [sprintf('doomed by %s', $how), $tenantId->toRfc4122()]);

        switch ($how) {
            case 'exception':
                throw new RuntimeException('The isolation probe died after writing.');
            case 'statement-timeout':
                $this->connection->executeStatement("SET LOCAL statement_timeout = '50ms'");
                $this->connection->executeQuery('SELECT pg_sleep(?)', [1]);
                break;
            case 'connection-lost':
                $this->connection->executeQuery('SELECT pg_terminate_backend(pg_backend_pid())');
                break;
            case 'timeout':
                set_time_limit(1);
                $deadline = hrtime(true) + 10_000_000_000;
                while (hrtime(true) < $deadline) {
                    hash('sha256', random_bytes(64));
                }
                break;
            case 'exit':
                exit(1); // @phpstan-ignore workerExit.exit
        }

        throw new ConflictHttpException(sprintf('The isolation probe did not die by "%s".', $how));
    }

    /**
     * @return array{setting: mixed, principalSetting: mixed, visible: list<mixed>, memberships: list<array{tenant: mixed, user: mixed}>}
     *                app.tenant_id, app.principal_id, and the tenant and membership rows the policies show
     */
    private function tenantData(): array
    {
        $memberships = $this->connection->fetchAllNumeric('SELECT tenant_id, user_id FROM membership WHERE role <> ? ORDER BY tenant_id, user_id', ['']);

        return [
            'setting' => self::ulidOf($this->connection->fetchOne('SELECT current_setting(?, true)', ['app.tenant_id'])),
            'principalSetting' => $this->connection->fetchOne('SELECT current_setting(?, true)', ['app.principal_id']),
            'visible' => array_map(self::ulidOf(...), $this->connection->fetchFirstColumn('SELECT tenant_id FROM tenant WHERE status <> ? ORDER BY tenant_id', [''])),
            'memberships' => array_map(static fn(array $row): array => ['tenant' => self::ulidOf($row[0] ?? null), 'user' => $row[1] ?? null], $memberships),
        ];
    }

    /**
     * @param list<mixed> $parameters
     *
     * @return array<string, mixed>
     */
    private function row(string $sql, array $parameters): array
    {
        $row = $this->connection->fetchAssociative($sql, $parameters);

        return false === $row ? [] : $row;
    }

    private function principal(): ?string
    {
        return $this->security->getUser()?->getUserIdentifier();
    }

    /**
     * @return array<string, list<string>> the identifiers the entity manager holds, by the short name of their class
     */
    private function identityMap(): array
    {
        $map = [];
        foreach ($this->entityManager->getUnitOfWork()->getIdentityMap() as $class => $entities) {
            $map[substr($class, (int) strrpos($class, '\\') + 1)] = array_map(strval(...), array_keys($entities));
        }

        return $map;
    }

    /**
     * Inserts a row of another tenant in a savepoint, and returns the SQLSTATE that refused it, or null.
     */
    private function insertTenant(Ulid $tenantId, Ulid $organizationId): ?string
    {
        $now = new DateTimeImmutable()->format(DATE_ATOM);
        try {
            $this->connection->transactional(fn(): int|string => $this->connection->insert('tenant', [
                'tenant_id' => $tenantId->toRfc4122(),
                'organization_id' => $organizationId->toRfc4122(),
                'name' => 'inserted by another tenant',
                'founder_id' => Uuid::v4()->toRfc4122(),
                'workflow_run' => new Ulid()->toRfc4122(),
                'run_started_at' => $now,
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        } catch (DriverException $exception) {
            return $exception->getSQLState();
        }

        return null;
    }

    private static function ulid(string $value): Ulid
    {
        if (!Ulid::isValid($value, \Symfony\Component\Uid\Ulid::FORMAT_BASE_32)) {
            throw new BadRequestHttpException('The isolation probe needs the other tenant as a ULID in "other".');
        }

        return Ulid::fromString($value);
    }

    /**
     * The ULID of a UUID that the database gives, or what it gave instead.
     */
    private static function ulidOf(mixed $uuid): mixed
    {
        return is_string($uuid) && 1 === preg_match(self::UUID, $uuid) ? Ulid::fromRfc4122($uuid)->toString() : $uuid;
    }
}
