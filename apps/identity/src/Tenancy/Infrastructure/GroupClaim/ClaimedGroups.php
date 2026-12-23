<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\GroupClaim;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use GardenManager\Identity\Tenancy\Application\Command\SyncClaimedGroupsCommand;
use GardenManager\Identity\Tenancy\Application\PersonalPrincipal;
use GardenManager\Identity\Tenancy\Application\Query\ListMembershipTenantsQuery;
use GardenManager\Identity\Tenancy\Infrastructure\Http\Api\AccessTokenClaims;
use GardenManager\Platform\Authz\Exception\OpenFgaException;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Tenancy\TenantContext;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * Lets the groups of a member follow the group claim of the access token of the request. Row-level security shows the
 * rows of a tenant only to a transaction that began inside it, so each tenant has one of its own. A failure is logged,
 * leaves the groups of its tenant as they were and never fails the request; the next login tries again.
 */
final readonly class ClaimedGroups
{
    /**
     * @param float $seconds     no tenant begins after these, since web waits 5 s for the answer of a login
     * @param int   $lockTimeout how long a tenant waits for each lock, in milliseconds
     */
    public function __construct(
        private GroupClaimMappings $mappings,
        private AccessTokenClaims $claims,
        private QueryBus $queries,
        private CommandBus $commands,
        private TenantTransaction $transaction,
        private Connection $connection,
        private TenantContext $context,
        private ManagerRegistry $doctrine,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private float $seconds = 2.0,
        private int $lockTimeout = 500,
    ) {}

    /**
     * Once the open transaction, one outside every tenant, commits: every tenant of the user, those that a mapping names
     * first. In the others a mapping that is gone may have left the user in a group.
     */
    public function followAfterCommit(Principal $user): void
    {
        $groups = $this->claimed();
        if (null === $groups) {
            return;
        }
        $tenants = $this->queries->ask(new ListMembershipTenantsQuery($user));
        usort($tenants, static fn(Ulid $a, Ulid $b): int => array_key_exists((string) $b, $groups) <=> array_key_exists((string) $a, $groups));
        if ([] !== $tenants) {
            $this->transaction->afterCommit(function () use ($user, $tenants, $groups): void {
                $this->sync(PersonalPrincipal::idOf($user), $tenants, $groups);
            });
        }
    }

    /**
     * In the tenant that the user just joined, outside a transaction.
     */
    public function followIn(Principal $user, Ulid $tenantId): void
    {
        $groups = $this->claimed() ?? [];
        if ([] !== ($groups[(string) $tenantId] ?? [])) {
            $this->sync(PersonalPrincipal::idOf($user), [$tenantId], $groups);
        }
    }

    /**
     * @return array<string, list<Ulid>>|null the groups that the token names by tenant, or null to leave every group as it is
     */
    private function claimed(): ?array
    {
        if (!$this->mappings->enabled) {
            return null;
        }
        $values = $this->claims->values($this->mappings->claim);
        if (null === $values) {
            $this->logger->warning('The access token does not tell the values of the group claim {claim}: it refers to another source, or the claim is neither a text nor a list. The groups of the user stay as they are.', [
                'claim' => $this->mappings->claim,
            ]);

            return null;
        }
        try {
            return $this->mappings->groupsOf($values);
        } catch (InvalidGroupClaimMappings $exception) {
            $this->logger->error('The mapping of the group claim is invalid, so the groups of the user stay as they are.', ['exception' => $exception]);

            return null;
        }
    }

    /**
     * @param non-empty-list<Ulid>      $tenants
     * @param array<string, list<Ulid>> $groups  by tenant
     */
    private function sync(Uuid $userId, array $tenants, array $groups): void
    {
        $before = $this->context->current();
        $start = $this->clock->now();
        foreach ($tenants as $index => $tenantId) {
            if ((float) $this->clock->now()->format('U.u') - (float) $start->format('U.u') >= $this->seconds) {
                $this->logger->error('The time for the groups of {user} is up; {tenants} tenants wait for the next login.', [
                    'user' => $userId->toRfc4122(),
                    'tenants' => count($tenants) - $index,
                ]);
                break;
            }
            $this->context->reset();
            $this->context->enter($tenantId);
            try {
                $this->syncTenant(new SyncClaimedGroupsCommand(Principal::service('identity'), $tenantId, $userId, $groups[(string) $tenantId] ?? []));
            } catch (Throwable $exception) {
                $this->logger->error('The groups of {user} in the tenant {tenant} could not follow the group claim; the next login tries again.', [
                    'user' => $userId->toRfc4122(),
                    'tenant' => (string) $tenantId,
                    'exception' => $exception,
                ]);
                if ($exception instanceof OpenFgaException) {
                    break;
                }
            }
        }
        $this->context->reset();
        if (null !== $before) {
            $this->context->enter($before);
        }
    }

    private function syncTenant(SyncClaimedGroupsCommand $command): void
    {
        $this->forgetEntities();
        $this->transaction->run(function () use ($command): void {
            $this->connection->createQueryBuilder()
                ->select("set_config('lock_timeout', :timeout, true)")
                ->setParameter('timeout', $this->lockTimeout . 'ms')
                ->executeQuery()
                ->free();
            $this->commands->dispatch($command);
        });
    }

    /**
     * Clears the entity manager, or replaces it once a failure closed it.
     */
    private function forgetEntities(): void
    {
        $manager = $this->doctrine->getManager();
        if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
            $this->doctrine->resetManager();

            return;
        }
        $manager->clear();
    }
}
