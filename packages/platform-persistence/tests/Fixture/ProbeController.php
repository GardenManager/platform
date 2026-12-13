<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Fixture;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Platform\Persistence\Tests\Fixture\Entity\Probe;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Probes the tenant connection from inside a request.
 */
final readonly class ProbeController
{
    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * The settings of the transaction and the backend that serves it.
     */
    public function settings(): JsonResponse
    {
        $row = $this->connection->fetchAssociative(
            "SELECT current_setting('app.tenant_id', true) AS tenant, current_setting('app.principal_id', true) AS principal, current_setting('transaction_read_only') AS read_only, pg_backend_pid() AS backend",
        );

        return new JsonResponse($row);
    }

    public function write(Request $request): Response
    {
        $this->connection->insert(Probe::TABLE, ['id' => self::id($request), 'note' => 'written']);

        return new Response('written');
    }

    public function writeThenFail(Request $request): Response
    {
        $this->connection->insert(Probe::TABLE, ['id' => self::id($request), 'note' => 'written before the failure']);

        throw new RuntimeException('The probe failed after writing.');
    }

    public function writeAndLeaveOpen(Request $request): Response
    {
        $this->connection->beginTransaction();
        $this->connection->insert(Probe::TABLE, ['id' => self::id($request), 'note' => 'written in a transaction left open']);

        return new Response('left open');
    }

    /**
     * Catches the failure of a statement outside a savepoint and answers as if nothing happened.
     */
    public function swallowFailure(Request $request): Response
    {
        $this->connection->insert(Probe::TABLE, ['id' => self::id($request), 'note' => 'written before the failure']);
        try {
            $this->connection->insert(Probe::TABLE, ['id' => self::id($request), 'note' => 'a duplicate']);
        } catch (UniqueConstraintViolationException) {
            return new Response('swallowed');
        }

        return new Response('no failure');
    }

    /**
     * Catches the failure of a statement inside a savepoint.
     */
    public function swallowFailureInSavepoint(Request $request): Response
    {
        $this->connection->insert(Probe::TABLE, ['id' => self::id($request), 'note' => 'written before the failure']);
        try {
            $this->connection->transactional(static fn(Connection $connection): int|string => $connection->insert(Probe::TABLE, ['id' => self::id($request), 'note' => 'a duplicate']));
        } catch (UniqueConstraintViolationException) {
            return new Response('swallowed in a savepoint');
        }

        return new Response('no failure');
    }

    /**
     * Writes what violates a deferred constraint, which fails at COMMIT.
     */
    public function failAtCommit(Request $request): Response
    {
        $this->connection->insert(Database::DEFERRED_TABLE, ['id' => self::id($request)]);
        $this->connection->insert(Database::DEFERRED_TABLE, ['id' => self::id($request)]);

        return new Response('written twice');
    }

    public function persist(Request $request): Response
    {
        $this->entityManager->persist(new Probe(self::id($request), 'persisted'));
        $this->entityManager->flush();

        return new Response('persisted');
    }

    /**
     * What the entity manager holds when the request begins.
     */
    public function entityManager(): JsonResponse
    {
        return new JsonResponse(['open' => $this->entityManager->isOpen(), 'managed' => $this->entityManager->getUnitOfWork()->size()]);
    }

    public function live(): Response
    {
        return new Response('live');
    }

    private static function id(Request $request): string
    {
        return $request->query->getString('id');
    }
}
