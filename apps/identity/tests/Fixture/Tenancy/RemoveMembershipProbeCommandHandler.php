<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use GardenManager\Identity\Tenancy\Application\TenancyAccess;
use GardenManager\Identity\Tenancy\Domain\Persistence\MembershipRepository;
use LogicException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Removes the membership in the entity manager, revokes its access and records how many memberships of the user the
 * transaction still saw right after the revocation.
 */
#[AsMessageHandler(bus: 'command.bus')]
final class RemoveMembershipProbeCommandHandler
{
    public static ?int $rowsAfterRevocation = null;

    public function __construct(
        private readonly MembershipRepository $memberships,
        private readonly TenancyAccess $access,
        private readonly EntityManagerInterface $entityManager,
        private readonly Connection $connection,
    ) {}

    public function __invoke(RemoveMembershipProbeCommand $command): void
    {
        foreach ($this->memberships->ofTenantForShare($command->tenantId) as $membership) {
            if (!$membership->userId()->equals($command->userId)) {
                continue;
            }
            $this->entityManager->remove($membership);
            $this->access->revokeNow($membership);
            $rows = $this->connection->createQueryBuilder()
                ->select('count(*)')
                ->from('membership')
                ->where('user_id = :user')
                ->setParameter('user', $command->userId->toRfc4122())
                ->fetchOne();
            self::$rowsAfterRevocation = is_numeric($rows) ? (int) $rows : null;

            return;
        }

        throw new LogicException(sprintf('The user %s has no membership in the tenant %s.', $command->userId->toRfc4122(), $command->tenantId));
    }
}
